<?php
declare(strict_types=1);

final class AdaptiveFeedOrderFeedback {
	public const MAX_PHRASE_LENGTH = 100;
	private AdaptiveFeedOrderJsonStore $store;

	public function __construct(string $directory) {
		$this->store = new AdaptiveFeedOrderJsonStore($directory, 'feedback');
	}

	/** @return array{bumps: list<string>, demotions: list<string>, feeds: array<int,list<string>>} */
	public function read(): array {
		return self::validated($this->store->read());
	}

	public static function anchor(string $phrase, int $feedId): string {
		return 'adaptive-lowered-' . $feedId . '-' . substr(hash('sha256', $phrase), 0, 16);
	}

	private static function validated(?array $data): array {
		if ($data === null) {
			return ['bumps' => [], 'demotions' => [], 'feeds' => []];
		}
		if (!is_array($data['bumps'] ?? null) || !is_array($data['demotions'] ?? null)
				|| !is_array($data['feeds'] ?? [])) {
			throw new RuntimeException('Could not read the article feedback.');
		}
		return [
			'bumps' => array_values(array_filter($data['bumps'], 'is_string')),
			'demotions' => array_values(array_filter($data['demotions'], 'is_string')),
			'feeds' => array_map(static fn (array $phrases): array => array_values(array_filter($phrases, 'is_string')),
				array_filter($data['feeds'] ?? [], 'is_array')),
		];
	}

	/** @param 'bumps'|'demotions' $key */
	public function update(string $key, string $value, bool $add, int $feedId = 0): bool {
		$changed = false;
		$this->store->update(static function (?array $current) use ($key, $value, $add, $feedId, &$changed): array {
			$data = self::validated($current);
			$values = $feedId > 0 ? ($data['feeds'][$feedId] ?? []) : $data[$key];
			$index = array_search($value, $values, true);
			if ($add === ($index !== false)) {
				return $data;
			}
			if ($add) {
				array_unshift($values, $value);
			} else {
				array_splice($values, $index, 1);
			}
			if ($feedId === 0) {
				$data[$key] = $values;
			} elseif ($values === []) {
				unset($data['feeds'][$feedId]);
			} else {
				$data['feeds'][$feedId] = $values;
			}
			$changed = true;
			return $data;
		});
		return $changed;
	}
}
