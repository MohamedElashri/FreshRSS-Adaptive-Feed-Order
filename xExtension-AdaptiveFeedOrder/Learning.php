<?php
declare(strict_types=1);

final class AdaptiveFeedOrderLearning {
	public const FORMAT = 'adaptive-feed-order-learning';
	public const VERSION = 1;
	public const MAX_IMPORT_BYTES = 8388608;
	private const SAMPLE_LIMIT = 100;
	private AdaptiveFeedOrderJsonStore $store;

	public function __construct(string $directory) {
		$this->store = new AdaptiveFeedOrderJsonStore($directory, 'learning');
	}

	private static function state(?array $data): array {
		if ($data === null) {
			return ['version' => self::VERSION, 'dirty' => true, 'local' => [], 'imported' => [], 'index' => []];
		}
		if (($data['version'] ?? null) !== self::VERSION || !is_bool($data['dirty'] ?? null)
				|| !is_array($data['local'] ?? null) || !is_array($data['imported'] ?? null)
				|| !is_array($data['index'] ?? null)) {
			throw new RuntimeException('Could not read the learning index.');
		}
		return $data;
	}

	public function invalidate(): void {
		$this->store->update(static function (?array $current): array {
			$state = self::state($current);
			$state['dirty'] = true;
			return $state;
		});
	}

	/** @return array{format: string, version: int, updated_at: string, samples: list<array{title: string, received_at: int}>, terms: list<array{term: string, weight: float}>} */
	public function index(): array {
		$state = self::state($this->store->read());
		if (!$state['dirty']) {
			return $state['index'];
		}
		$state = $this->store->update(static function (?array $current): array {
			$state = self::state($current);
			if ($state['dirty']) {
				$samples = [];
				$dao = FreshRSS_Factory::createEntryDao();
				foreach ($dao->listWhere('S', limit: self::SAMPLE_LIMIT) as $entry) {
					if (str_starts_with($entry->guid(), 'urn:freshrss:reading-priority:')) {
						continue;
					}
					$samples[] = [
						'title' => AdaptiveFeedOrderRanking::normalize($entry->title()),
						'received_at' => (int)$entry->dateAdded(raw: true),
					];
				}
				$state['local'] = $samples;
				$state['index'] = self::build($samples, $state['imported']);
				$state['dirty'] = false;
			}
			return $state;
		});
		return $state['index'];
	}

	/** @return array<string, float> */
	public function weights(): array {
		return array_column($this->index()['terms'], 'weight', 'term');
	}

	public function import(string $json): void {
		if (strlen($json) > self::MAX_IMPORT_BYTES) {
			throw new InvalidArgumentException('Choose a learning JSON file under 8 MiB.');
		}
		$data = json_decode($json, true);
		if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT
				|| ($data['version'] ?? null) !== self::VERSION || !is_array($data['samples'] ?? null)
				|| !array_is_list($data['samples']) || count($data['samples']) > self::SAMPLE_LIMIT) {
			throw new InvalidArgumentException('Choose a supported Adaptive Feed Order learning export.');
		}
		$samples = [];
		foreach ($data['samples'] as $sample) {
			if (!is_array($sample) || !is_string($sample['title'] ?? null) || strlen($sample['title']) > 8192
					|| !is_int($sample['received_at'] ?? null) || $sample['received_at'] < 0) {
				throw new InvalidArgumentException('The learning file contains an invalid title sample.');
			}
			$samples[] = [
				'title' => AdaptiveFeedOrderRanking::normalize($sample['title']),
				'received_at' => $sample['received_at'],
			];
		}
		$this->store->update(static function (?array $current) use ($samples): array {
			$state = self::state($current);
			$state['imported'] = self::combine($state['imported'], $samples);
			$state['index'] = self::build($state['local'], $state['imported']);
			return $state;
		});
	}

	private static function build(array $local, array $imported): array {
		$samples = self::combine($local, $imported);
		$terms = [];
		foreach (AdaptiveFeedOrderRanking::learnFromTitles(array_column($samples, 'title')) as $term => $weight) {
			$terms[] = ['term' => (string)$term, 'weight' => $weight];
		}
		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'updated_at' => gmdate(DATE_ATOM),
			'samples' => $samples,
			'terms' => $terms,
		];
	}

	private static function combine(array $local, array $imported): array {
		$samples = array_merge($local, $imported);
		usort($samples, static fn (array $a, array $b): int => $b['received_at'] <=> $a['received_at']);
		$unique = [];
		foreach ($samples as $sample) {
			if ($sample['title'] !== '' && !isset($unique[$sample['title']])) {
				$unique[$sample['title']] = $sample;
			}
		}
		return array_slice(array_values($unique), 0, self::SAMPLE_LIMIT);
	}
}
