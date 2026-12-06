<?php
declare(strict_types=1);

final class AdaptiveFeedOrderView extends FreshRSS_View {
	public array $adaptiveResponse = [];
}

final class FreshExtension_adaptivefeedorder_Controller extends FreshRSS_ActionController {
	/** @var AdaptiveFeedOrderView */
	protected $view;

	public function __construct() {
		parent::__construct(AdaptiveFeedOrderView::class);
	}

	public function saveAction(): void {
		if (!FreshRSS_Auth::hasAccess() || !Minz_Request::isPost()) {
			Minz_Error::error(403);
			return;
		}
		$id = Minz_Request::paramInt('id');
		$mode = Minz_Request::paramString('mode');
		if ($mode !== 'inherit' && !isset(AdaptiveFeedOrderExtension::MODES[$mode])) {
			Minz_Error::error(400);
			return;
		}
		$dao = FreshRSS_Factory::createFeedDao();
		$feed = $dao->searchById($id);
		if ($feed === null) {
			Minz_Error::error(404);
			return;
		}
		$return = ['c' => 'subscription', 'a' => 'feed', 'params' => ['id' => $id]];
		$override = $mode === 'inherit' ? null : $mode;
		if (!$dao->updateFeedAttribute($feed, AdaptiveFeedOrderExtension::MODE_ATTRIBUTE, $override)) {
			Minz_Request::bad('Could not save article order.', $return);
			return;
		}
		invalidateHttpCache();
		Minz_Request::good('Article order saved.', $return);
	}

	public function detailsAction(): void {
		$extension = $this->signedInExtension();
		if ($extension === null) {
			$this->reply(['error' => 'Sign in to see the ranking.'], 403);
			return;
		}
		$entry = $this->findArticle();
		if ($entry === null) {
			$this->reply(['error' => 'This article is no longer available.'], 404);
			return;
		}

		$token = Minz_Request::paramString('ranking');
		$snapshot = AdaptiveFeedOrderPage::snapshot($token);
		$reasons = [];
		$rank = $token === '' ? 'native' : 'expired';
		$mixed = false;
		if ($snapshot !== null) {
			$rank = 'older';
			if (in_array($entry->id(), $snapshot['ids'], true)) {
				$rank = in_array($entry->id(), $snapshot['bumps'], true) ? 'bumped' : 'scored';
				if ($rank === 'scored') {
					$feedPhrases = $snapshot['feedRules'][$entry->feedId()] ?? [];
					$rules = AdaptiveFeedOrderRanking::rulesForFeed($snapshot['rules'], $feedPhrases);
					$reasons = AdaptiveFeedOrderRanking::assess($entry, $rules, $snapshot['weights'])['reasons'];
					foreach ($reasons as &$reason) {
						if ($reason['kind'] === 'star') {
							continue;
						}
						$target = $extension->settingsRoute();
						$target['params']['afoRule'] = $reason['phrase'];
						$target['params']['#'] = 'adaptive-keywords';
						if ($reason['kind'] === 'lower') {
							if (in_array($reason['phrase'], $feedPhrases, true)) {
								$target['params']['#'] = AdaptiveFeedOrderFeedback::anchor($reason['phrase'], $entry->feedId());
							} elseif (in_array($reason['phrase'], $snapshot['globalDemotions'], true)) {
								$target['params']['#'] = AdaptiveFeedOrderFeedback::anchor($reason['phrase'], 0);
							}
						}
						$reason['editUrl'] = Minz_Url::display($target, 'php');
					}
					unset($reason);
					$mixed = in_array($entry->id(), $snapshot['mixed'], true);
				}
			}
		}
		$suggestions = array_values(array_unique(array_merge(
			array_column(array_filter($reasons, static fn (array $reason): bool => $reason['kind'] !== 'lower'), 'phrase'),
			AdaptiveFeedOrderRanking::suggestions($entry),
		)));
		$this->reply([
			'title' => self::plainTitle($entry),
			'rank' => $rank,
			'reasons' => $reasons,
			'mixed' => $mixed,
			'feed' => $entry->feedId(),
			'suggestions' => array_slice($suggestions, 0, 6),
		]);
	}

	public function previewAction(): void {
		if (!FreshRSS_Auth::hasAccess()) {
			$this->reply(['error' => 'Sign in to preview a rule.'], 403);
			return;
		}
		$entry = $this->findArticle();
		$phrase = $this->phrase();
		if ($entry === null || $phrase === '' || !AdaptiveFeedOrderRanking::containsPhrase($entry, $phrase)) {
			$this->reply(['error' => 'Choose a phrase that appears in the article.'], 422);
			return;
		}
		$feedOnly = Minz_Request::paramString('scope') === 'feed';
		$dao = FreshRSS_Factory::createEntryDao();
		$examples = [];
		$checked = 0;
		$matches = 0;
		foreach ($dao->listWhere($feedOnly ? 'f' : 'A', $feedOnly ? $entry->feedId() : 0,
				limit: AdaptiveFeedOrderPage::RANKED_LIMIT) as $candidate) {
			if ($candidate->id() === $entry->id()) {
				continue;
			}
			$checked++;
			if (AdaptiveFeedOrderRanking::containsPhrase($candidate, $phrase)) {
				$matches++;
				if (count($examples) < 3) {
					$examples[] = self::plainTitle($candidate);
				}
			}
		}
		$this->reply(['checked' => $checked, 'matches' => $matches, 'examples' => $examples]);
	}

	public function feedbackAction(): void {
		$extension = $this->signedInExtension();
		if (!$extension instanceof AdaptiveFeedOrderExtension || !Minz_Request::isPost()) {
			$this->reply(['error' => 'Sign in to change article priority.'], 403);
			return;
		}
		$operation = Minz_Request::paramString('operation');
		if (!in_array($operation, ['bump', 'unbump', 'lower', 'restore'], true)) {
			$this->reply(['error' => 'Unknown priority action.'], 400);
			return;
		}

		$articleAction = $operation === 'bump' || $operation === 'unbump';
		$entry = $operation === 'restore' ? null : $this->findArticle();
		if ($entry === null && $operation !== 'restore') {
			$this->reply(['error' => 'This article is no longer available.'], 404);
			return;
		}
		$value = $articleAction ? $entry->id() : $this->phrase();
		if ($value === '' || ($operation === 'lower' && !AdaptiveFeedOrderRanking::containsPhrase($entry, $value))) {
			$this->reply(['error' => 'Choose a phrase that appears in the article.'], 422);
			return;
		}

		try {
			$feedId = match ($operation) {
				'lower' => Minz_Request::paramString('scope') === 'feed' ? $entry->feedId() : 0,
				'restore' => max(0, Minz_Request::paramInt('feed')),
				default => 0,
			};
			$changed = $extension->feedback()->update($articleAction ? 'bumps' : 'demotions', $value,
				$operation === 'bump' || $operation === 'lower', $feedId);
		} catch (RuntimeException | JsonException $error) {
			Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			$this->reply(['error' => 'Your change could not be saved. Try again.'], 500);
			return;
		}
		invalidateHttpCache();
		$this->reply(['value' => $value, 'changed' => $changed, 'feed' => $feedId]);
	}

	public function removeRuleAction(): void {
		$extension = Minz_ExtensionManager::findExtension(AdaptiveFeedOrderExtension::NAME);
		if (!$extension instanceof AdaptiveFeedOrderExtension || !FreshRSS_Auth::hasAccess() || !Minz_Request::isPost()) {
			Minz_Error::error(403);
			return;
		}
		$return = $extension->settingsRoute();
		try {
			$extension->feedback()->update('demotions', $this->phrase(), false, max(0, Minz_Request::paramInt('feed')));
		} catch (RuntimeException | JsonException $error) {
			Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			Minz_Request::bad('Could not remove the phrase.', $return);
			return;
		}
		invalidateHttpCache();
		Minz_Request::good('Phrase removed.', $return);
	}

	public function downloadLearningAction(): void {
		$extension = $this->signedInExtension();
		if ($extension === null) {
			$this->reply(['error' => 'Sign in to download your learning index.'], 403);
			return;
		}
		try {
			$index = $extension->learning()->index();
		} catch (RuntimeException | JsonException $error) {
			Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			$this->reply(['error' => 'The learning index could not be downloaded.'], 500);
			return;
		}
		header('Content-Disposition: attachment; filename="adaptive-learning.json"');
		$this->reply($index);
	}

	public function importLearningAction(): void {
		$extension = $this->signedInExtension();
		if ($extension === null || !Minz_Request::isPost()) {
			Minz_Error::error(403);
			return;
		}
		$return = $extension->settingsRoute();
		$file = $_FILES['learning_file'] ?? [];
		$temp = $file['tmp_name'] ?? null;
		if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($temp) || !is_uploaded_file($temp)
				|| ($file['size'] ?? 0) > AdaptiveFeedOrderLearning::MAX_IMPORT_BYTES) {
			Minz_Request::bad('Choose a learning JSON file under 8 MiB.', $return);
			return;
		}
		try {
			$json = file_get_contents($temp, false, null, 0, AdaptiveFeedOrderLearning::MAX_IMPORT_BYTES + 1);
			if ($json === false) {
				throw new RuntimeException('Could not read the uploaded learning file.');
			}
			$extension->learning()->import($json);
		} catch (InvalidArgumentException $error) {
			Minz_Request::bad($error->getMessage(), $return);
			return;
		} catch (RuntimeException | JsonException $error) {
			Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
			Minz_Request::bad('Could not save your learning index.', $return);
			return;
		}
		invalidateHttpCache();
		Minz_Request::good('Learning samples merged.', $return);
	}

	private function signedInExtension(): ?AdaptiveFeedOrderExtension {
		$extension = Minz_ExtensionManager::findExtension(AdaptiveFeedOrderExtension::NAME);
		return FreshRSS_Auth::hasAccess() && $extension instanceof AdaptiveFeedOrderExtension ? $extension : null;
	}

	private static function plainTitle(FreshRSS_Entry $entry): string {
		return html_entity_decode(strip_tags($entry->title()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function findArticle(): ?FreshRSS_Entry {
		$id = Minz_Request::paramString('id', plaintext: true);
		return ctype_digit($id) ? FreshRSS_Factory::createEntryDao()->searchById($id) : null;
	}

	private function phrase(): string {
		$phrase = AdaptiveFeedOrderRanking::normalize(Minz_Request::paramString('phrase', plaintext: true));
		return mb_strlen($phrase, 'UTF-8') <= AdaptiveFeedOrderFeedback::MAX_PHRASE_LENGTH ? $phrase : '';
	}

	private function reply(array $payload, int $status = 200): void {
		http_response_code($status);
		$this->view->adaptiveResponse = $payload;
		$this->view->_layout(null);
		$this->view->_path('adaptivefeedorder/response.phtml');
	}
}
