<?php
declare(strict_types=1);

require_once __DIR__ . '/Ranking.php';
require_once __DIR__ . '/FeedPage.php';
require_once __DIR__ . '/JsonStore.php';
require_once __DIR__ . '/Feedback.php';
require_once __DIR__ . '/Learning.php';

final class AdaptiveFeedOrderExtension extends Minz_Extension {
	public const NAME = 'Adaptive Feed Order';
	public const CONTROLLER = 'adaptivefeedorder';
	public const PRIORITY = 'afoPriority';
	public const MIX = 'afoMix';
	public const MODE_ATTRIBUTE = 'adaptiveFeedOrderMode';
	public const MODES = [
		'chronological' => 'Chronological',
		'adaptive' => 'Adaptive',
	];

	private bool $reading = false;
	private bool $priority = false;
	private bool $mix = false;
	private string $rankingToken = '';
	private int $bumpedCount = 0;
	/** @var list<string> */
	private array $bumps = [];

	public function init(): void {
		parent::init();
		$this->registerController(self::CONTROLLER);
		$this->registerViews();
		$this->registerHook(Minz_HookType::ActionExecute, [$this, 'orderFeed'], 1000);
		$this->registerHook(Minz_HookType::NavMenu, [$this, 'priorityLink']);
		$this->registerHook(Minz_HookType::JsVars, [$this, 'readingData']);
		$this->registerHook(Minz_HookType::EntriesFavorite, [$this, 'starsChanged']);
		Minz_View::appendStyle($this->getFileUrl('reading.css'));
	}

	public function handleConfigureAction(): void {
		if (FreshRSS_Auth::hasAccess()) {
			Minz_View::appendScript($this->getFileUrl('settings.js'), async: false);
		}
		if (!Minz_Request::isPost() || !FreshRSS_Auth::hasAccess()) {
			return;
		}
		$keywords = Minz_Request::paramString('adaptive_keywords', plaintext: true);
		$default = Minz_Request::paramString('adaptive_default_mode');
		$this->setUserConfiguration([
			'keywords' => mb_substr($keywords, 0, 4000, 'UTF-8'),
			'learn' => Minz_Request::paramBoolean('adaptive_learn'),
			'default_mode' => isset(self::MODES[$default]) ? $default : $this->defaultMode(),
		]);
		invalidateHttpCache();
	}

	public function orderFeed(Minz_ActionController $controller): bool {
		$action = Minz_Request::actionName();
		if (!$controller instanceof FreshRSS_index_Controller || !in_array($action, ['normal', 'reader'], true)
			|| !FreshRSS_Auth::hasAccess()) {
			return true;
		}
		$this->reading = true;
		Minz_View::appendScript($this->getFileUrl('reading.js'), async: false);
		try {
			$feedback = $this->feedback()->read();
			$this->bumps = $feedback['bumps'];
		} catch (RuntimeException $error) {
			Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			$feedback = ['bumps' => [], 'demotions' => [], 'feeds' => []];
		}

		$get = Minz_Request::paramString('get');
		$this->priority = $get === 'A' && Minz_Request::paramBoolean(self::PRIORITY);
		$this->mix = $this->priority && Minz_Request::paramBoolean(self::MIX);
		$id = 0;
		if ($this->priority) {
			$mode = 'adaptive';
			if (Minz_Request::paramInt('state') === 0) {
				Minz_Request::_param('state', (string)FreshRSS_Entry::STATE_NOT_READ);
			}
		} elseif (preg_match('/^f_([1-9][0-9]*)$/D', $get, $match)) {
			$id = (int)$match[1];
			$feed = FreshRSS_Category::findFeed(FreshRSS_Context::categories(), $id);
			if ($feed === null) {
				return true;
			}
			$mode = self::feedOverride($feed) ?? $this->defaultMode();
		} else {
			return true;
		}

		// Keep the native action's auth, request handling, sidebar, filters and layout.
		if ($action === 'normal') {
			$controller->normalAction();
		} else {
			$controller->readerAction();
		}
		$view = $controller->view();
		if (!$view instanceof FreshRSS_View) {
			return false;
		}
		if ($this->priority) {
			FreshRSS_View::prependTitle('Priority · ');
		}
		if ($mode === 'chronological') {
			if (Minz_Request::paramString(AdaptiveFeedOrderPage::CURSOR) !== '') {
				$this->endPagination($view);
			}
			if (!in_array(FreshRSS_Context::$sort, ['id', 'date'], true)) {
				FreshRSS_Context::$sort = 'id';
			}
			return false;
		}

		try {
			$rules = AdaptiveFeedOrderRanking::rulesForFeed(AdaptiveFeedOrderRanking::rules($this->keywords()), $feedback['demotions']);
			$page = new AdaptiveFeedOrderPage(
				$this->priority ? 'A' : 'f', $id, $rules, $feedback['demotions'], $feedback['feeds'],
				$this->learn() ? $this->learning() : null, $this->bumps, $this->mix,
			);
			[$entries, $token] = $page->load();
		} catch (Throwable $error) {
			Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			if (FreshRSS_Context::$continuation_id === '0') {
				return false; // The native first page remains available if ranking fails.
			}
			[$entries, $token] = [[], ''];
		}
		if ($entries === [] && $this->endPagination($view)) {
			return false;
		}
		$this->rankingToken = $token;
		$this->bumpedCount = count(AdaptiveFeedOrderPage::snapshot($token)['bumps'] ?? []);
		if (Minz_Request::paramBoolean('ajax') && $token !== '') {
			header('X-Adaptive-Order-Token: ' . $token);
			header('X-Adaptive-Order-Bumped: ' . $this->bumpedCount);
		}
		FreshRSS_Context::$sort = 'adaptive';
		FreshRSS_Context::$order = 'DESC';
		$next = count($entries) > FreshRSS_Context::$number ? $entries[array_key_last($entries)]->id() : '0';
		$view->callbackBeforeEntries = static function (FreshRSS_View $view) use ($entries): void {
			$view->entries = $entries;
			ob_start(); // FreshRSS buffers one article, including the pagination sentinel.
		};
		$view->callbackBeforePagination = static function (FreshRSS_View $view, int $count, FreshRSS_Entry $last) use ($token, $next): void {
			if ($next !== '0' && $next === $last->id()) {
				ob_clean();
			}
			FreshRSS_Context::$continuation_id = $next;
			Minz_Request::_param(AdaptiveFeedOrderPage::CURSOR, $next === '0' ? null : $token);
			ob_end_flush();
		};
		return false;
	}

	public function feedback(): AdaptiveFeedOrderFeedback {
		return new AdaptiveFeedOrderFeedback($this->getExtensionUserPath());
	}

	public function learning(): AdaptiveFeedOrderLearning {
		return new AdaptiveFeedOrderLearning($this->getExtensionUserPath());
	}

	public function starsChanged(array $ids, bool $isFavorite): void {
		if (Minz_User::name() !== null) {
			try {
				$this->learning()->invalidate();
			} catch (RuntimeException | JsonException $error) {
				Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			}
		}
	}

	public function priorityLink(): string {
		if (!FreshRSS_Auth::hasAccess()) {
			return '';
		}
		$url = Minz_Url::display(self::priorityRoute($this->mix));
		$active = $this->priority;
		$mix = $this->mix;
		$mixUrl = $active ? Minz_Url::display(Minz_Request::modifiedCurrentRequest([
			self::MIX => $mix ? null : '1', 'cid' => null, AdaptiveFeedOrderPage::CURSOR => null, 'idMax' => null,
		])) : '';
		ob_start();
		require __DIR__ . '/views/adaptivefeedorder/reading.phtml';
		return (string)ob_get_clean();
	}

	private static function priorityRoute(bool $mix = false): array {
		return [
			'c' => 'index',
			'a' => Minz_Request::actionName() === 'reader' ? 'reader' : 'normal',
			'params' => ['get' => 'A', self::PRIORITY => '1', 'state' => FreshRSS_Entry::STATE_NOT_READ, self::MIX => $mix ? '1' : null],
		];
	}

	public function readingData(array $vars): array {
		if ($this->reading) {
			$vars['adaptiveFeedOrder'] = [
				'details' => Minz_Url::display(['c' => self::CONTROLLER, 'a' => 'details'], 'php'),
				'preview' => Minz_Url::display(['c' => self::CONTROLLER, 'a' => 'preview'], 'php'),
				'feedback' => Minz_Url::display(['c' => self::CONTROLLER, 'a' => 'feedback'], 'php'),
				'keywords' => Minz_Url::display($this->settingsRoute(), 'php'),
				'priorityUrl' => Minz_Url::display(self::priorityRoute($this->mix), 'php'),
				'mix' => $this->mix,
				'priority' => $this->priority,
				'token' => $this->rankingToken,
				'bumps' => $this->bumps,
				'bumpedCount' => $this->bumpedCount,
				'maxPhraseLength' => AdaptiveFeedOrderFeedback::MAX_PHRASE_LENGTH,
			];
		}
		return $vars;
	}

	public function settingsRoute(): array {
		return ['c' => 'extension', 'a' => 'configure', 'params' => ['e' => self::NAME]];
	}

	private function endPagination(FreshRSS_View $view): bool {
		if (!Minz_Request::paramBoolean('ajax') || FreshRSS_Context::$continuation_id === '0') {
			return false;
		}
		FreshRSS_Context::$continuation_id = '0';
		$view->_path('adaptivefeedorder/end.phtml');
		$view->_layout(null);
		return true;
	}

	public function keywords(): string {
		return $this->getUserConfigurationString('keywords') ?? '';
	}

	public function learn(): bool {
		return $this->getUserConfigurationBool('learn') ?? true;
	}

	public function defaultMode(): string {
		$mode = $this->getUserConfigurationString('default_mode') ?? '';
		return isset(self::MODES[$mode]) ? $mode : 'chronological';
	}

	public static function feedOverride(FreshRSS_Feed $feed): ?string {
		$mode = $feed->attributeString(self::MODE_ATTRIBUTE) ?? '';
		return isset(self::MODES[$mode]) ? $mode : null;
	}
}
