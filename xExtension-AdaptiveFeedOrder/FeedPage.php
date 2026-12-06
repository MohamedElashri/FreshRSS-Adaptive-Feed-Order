<?php
declare(strict_types=1);

final class AdaptiveFeedOrderPage {
	public const CURSOR = 'adaptiveOrderCursor';
	private const SESSION_KEY = 'adaptiveFeedOrderSnapshots';
	public const RANKED_LIMIT = 200;
	private const MIXED_PREFIX = 12;
	private const SOURCE_LIMIT = 2;
	private const SNAPSHOT_LIMIT = 12;
	private const SNAPSHOT_TTL = 1800;

	/**
	 * @param array<string|int, int> $rules
	 * @param list<string> $bumps
	 */
	public function __construct(
		private string $type,
		private int $feedId,
		private array $rules,
		private array $globalDemotions,
		private array $feedRules,
		private ?AdaptiveFeedOrderLearning $learning,
		private array $bumps,
		private bool $mix,
	) {
	}

	/** @return array{list<FreshRSS_Entry>, string} */
	public function load(): array {
		$dao = FreshRSS_Factory::createEntryDao();
		$limit = FreshRSS_Context::$number + 1;
		$state = FreshRSS_Context::$state;
		$search = FreshRSS_Context::$search;
		$hours = FreshRSS_Context::$sinceHours;
		$cursor = FreshRSS_Context::$continuation_id;
		$offset = FreshRSS_Context::$offset;
		$scope = hash('sha256', serialize([$this->type, $this->feedId, $state, $search->toString(), $hours, $offset, $this->mix]));
		$token = Minz_Request::paramString(self::CURSOR);
		$snapshot = self::snapshot($token);
		if ($cursor !== '0' && ($snapshot === null || $snapshot['scope'] !== $scope)) {
			return [[], '']; // An expired or unrelated cursor cannot safely resume a ranked list.
		}

		if ($cursor === '0') {
			$min = $hours > 0 ? (string)(time() - $hours * 3600) . '000000' : '0';
			$max = FreshRSS_Context::$id_max;
			$head = iterator_to_array($dao->listWhere($this->type, $this->feedId, $state, $search,
				id_min: $min, id_max: $max, limit: self::RANKED_LIMIT + 1, offset: $offset), false);
			$tail = count($head) > self::RANKED_LIMIT ? array_pop($head)->id() : '0';
			try {
				$weights = $this->learning?->weights() ?? [];
			} catch (RuntimeException | JsonException $error) {
				Minz_Log::warning('Adaptive Feed Order: ' . $error->getMessage());
				$weights = [];
			}
			$ids = AdaptiveFeedOrderRanking::order($head, $this->rules, $weights, $this->feedRules);
			$available = [];
			foreach ($head as $entry) {
				$available[$entry->id()] = $entry;
			}
			$promoted = $this->matchingBumps($dao, $this->bumps, $state, $search, $min, $tail);
			foreach ($dao->listByIds($promoted) as $entry) {
				$available[$entry->id()] = $entry;
			}
			$bumped = array_values(array_intersect($this->bumps, array_keys($available)));
			$ids = array_values(array_diff($ids, $bumped));
			$ordered = $this->mix ? $this->mixSources($ids, $available) : $ids;
			$snapshot = [
				'user' => Minz_User::name(),
				'scope' => $scope,
				'expires' => time() + self::SNAPSHOT_TTL,
				'ids' => array_merge($bumped, $ordered),
				'min' => $min,
				'max' => $max,
				'tail' => $tail,
				'headMin' => $head === [] ? '0' : $head[array_key_last($head)]->id(),
				'bumps' => $bumped,
				'promoted' => $promoted,
				'rules' => $this->rules,
				'globalDemotions' => $this->globalDemotions,
				'feedRules' => $this->feedRules,
				'weights' => $weights,
				'mixed' => $this->mix ? array_values(array_diff_assoc($ordered, $ids)) : [],
			];
			$entries = $this->pick($snapshot['ids'], $available, $limit);
			$token = bin2hex(random_bytes(16));
			$this->remember($token, $snapshot);
		} else {
			FreshRSS_Context::$id_max = $snapshot['max'];
			$entries = [];
			$index = array_search($cursor, $snapshot['ids'], true);
			if ($index !== false) {
				$ids = array_slice($snapshot['ids'], $index);
				// Recheck the live FreshRSS filters before rendering saved IDs.
				$matching = $dao->listIdsWhere($this->type, $this->feedId, $state, $search,
					id_min: $snapshot['headMin'], id_max: $snapshot['max'], limit: 0) ?? [];
				$matching = array_merge($matching, $this->matchingBumps(
					$dao, array_values(array_intersect($ids, $snapshot['promoted'])), $state, $search,
					$snapshot['min'], $snapshot['tail'],
				));
				$remaining = array_slice(array_values(array_intersect($ids, $matching)), 0, $limit);
				$available = [];
				foreach ($dao->listByIds($remaining) as $entry) {
					$available[$entry->id()] = $entry;
				}
				$entries = $this->pick($remaining, $available, $limit);
				$cursor = '0';
			} elseif ($snapshot['tail'] === '0' || $cursor > $snapshot['tail']) {
				return [[], ''];
			}
		}

		if ($snapshot['tail'] !== '0' && count($entries) < $limit) {
			$promoted = array_fill_keys($snapshot['promoted'], true);
			foreach ($dao->listWhere($this->type, $this->feedId, $state, $search, id_min: $snapshot['min'],
					id_max: $snapshot['tail'], continuation_id: $cursor,
					limit: $limit - count($entries) + count($promoted)) as $entry) {
				if (isset($promoted[$entry->id()])) {
					continue;
				}
				$entries[] = $entry;
				if (count($entries) >= $limit) {
					break;
				}
			}
		}
		return [$entries, $token];
	}

	private function mixSources(array $ids, array $available): array {
		$first = [];
		$rest = [];
		$byFeed = [];
		foreach ($ids as $id) {
			$feed = $available[$id]->feedId();
			if (count($first) < self::MIXED_PREFIX && ($byFeed[$feed] ?? 0) < self::SOURCE_LIMIT) {
				$first[] = $id;
				$byFeed[$feed] = ($byFeed[$feed] ?? 0) + 1;
			} else {
				$rest[] = $id;
			}
		}
		return array_merge($first, $rest);
	}

	/** @param list<string> $ids
	 * @return list<string>
	 */
	private function matchingBumps(FreshRSS_EntryDAO $dao, array $ids, int $state, FreshRSS_BooleanSearch $search,
		string $min, string $max): array {
		if ($max === '0') {
			return [];
		}
		$result = [];
		foreach ($ids as $id) {
			if ($id >= $min && $id <= $max && $dao->listIdsWhere($this->type, $this->feedId, $state, $search,
					id_min: $id, id_max: $id, limit: 1)) {
				$result[] = $id;
			}
		}
		return $result;
	}

	private function pick(array $ids, array $available, int $limit): array {
		$result = [];
		foreach ($ids as $id) {
			if (isset($available[$id])) {
				$result[] = $available[$id];
				if (count($result) >= $limit) {
					break;
				}
			}
		}
		return $result;
	}

	public static function snapshot(string $token): ?array {
		$session = Minz_Session::paramArray(self::SESSION_KEY);
		$snapshot = $session[$token] ?? null;
		return is_array($snapshot) && $snapshot['expires'] >= time() && $snapshot['user'] === Minz_User::name()
			? $snapshot : null;
	}

	private function remember(string $token, array $snapshot): void {
		Minz_Session::lock();
		try {
			$pages = array_filter(Minz_Session::paramArray(self::SESSION_KEY),
				static fn (array $page): bool => $page['expires'] >= time());
			$pages[$token] = $snapshot;
			Minz_Session::_param(self::SESSION_KEY, array_slice($pages, -self::SNAPSHOT_LIMIT, preserve_keys: true));
		} finally {
			Minz_Session::unlock();
		}
	}
}
