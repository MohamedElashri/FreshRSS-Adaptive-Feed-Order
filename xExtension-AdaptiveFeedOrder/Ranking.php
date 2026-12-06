<?php
declare(strict_types=1);

final class AdaptiveFeedOrderRanking {
	private const STOP_WORDS = ' about after also among and any are been being best between blog can could dans des for from guide has have how into its just les more new news not now one our over que report says should than that the their them then these they this those through today too under une update use was were what when where which who why will with would you your ';

	public static function escape(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	public static function normalize(string $text): string {
		$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = mb_strtolower($text, 'UTF-8');
		// Ignore Arabic vowel marks when matching otherwise identical phrases.
		$text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}]/u', '', $text) ?? '';
		return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');
	}

	/** @return array<string, int> */
	public static function rules(string $text): array {
		$rules = [];
		foreach (preg_split('/\R/u', $text) ?: [] as $line) {
			$line = trim($line);
			$phrase = self::normalize($line);
			if ($phrase !== '') {
				$rules[$phrase] = str_starts_with($line, '-') ? -1 : 1;
			}
		}
		return $rules;
	}

	/** @return list<string> */
	private static function words(string $normalizedTitle): array {
		return array_values(array_unique(array_filter(explode(' ', $normalizedTitle), static function (string $word): bool {
			return mb_strlen($word, 'UTF-8') >= 3 && preg_match('/\p{L}/u', $word) === 1
				&& !str_contains(self::STOP_WORDS, " $word ");
		})));
	}

	/** @return list<string> */
	public static function suggestions(FreshRSS_Entry $entry): array {
		return array_slice(self::words(self::normalize($entry->title())), 0, 6);
	}

	public static function containsPhrase(FreshRSS_Entry $entry, string $phrase): bool {
		return str_contains(' ' . self::normalize($entry->title()) . ' ', " $phrase ")
			|| str_contains(' ' . self::normalizedBody($entry) . ' ', " $phrase ");
	}

	private static function normalizedBody(FreshRSS_Entry $entry): string {
		return self::normalize(mb_substr($entry->content(false), 0, 12000, 'UTF-8'));
	}

	/** @param list<string> $titles normalized, distinct title samples
	 *  @return array<string, float>
	 */
	public static function learnFromTitles(array $titles): array {
		$counts = [];
		foreach ($titles as $title) {
			foreach (self::words($title) as $word) {
				$counts[$word] = ($counts[$word] ?? 0) + 1;
			}
		}
		$weights = [];
		foreach ($counts as $word => $count) {
			if ($count >= 2) {
				$weights[$word] = min(1.75, log(1 + $count));
			}
		}
		return $weights;
	}

	public static function rulesForFeed(array $rules, array $phrases): array {
		return array_replace($rules, array_fill_keys($phrases, -1));
	}

	/**
	 *  @param array<string|int, int> $rules
	 *  @param array<string, float> $weights
	 *  @return array{score: float, reasons: list<array{kind: string, phrase: string, source: string}>}
	 */
	public static function assess(FreshRSS_Entry $entry, array $rules, array $weights): array {
		$title = ' ' . self::normalize($entry->title()) . ' ';
		$body = $rules === [] ? '' : ' ' . self::normalizedBody($entry) . ' ';
		$score = 0.0;
		$reasons = [];
		foreach ($rules as $phrase => $direction) {
			$needle = " $phrase ";
			$source = str_contains($title, $needle) ? 'title' : (str_contains($body, $needle) ? 'body' : '');
			if ($source !== '') {
				$score += $direction * ($source === 'title' ? 4 : 1);
				$reasons[] = [
					'kind' => $direction > 0 ? 'boost' : 'lower',
					'phrase' => (string)$phrase,
					'source' => $source,
				];
			}
		}
		$matches = array_intersect_key($weights, array_flip(self::words(trim($title))));
		arsort($matches);
		foreach (array_slice($matches, 0, 2, preserve_keys: true) as $word => $weight) {
			$score += $weight;
			$reasons[] = ['kind' => 'star', 'phrase' => (string)$word, 'source' => 'title'];
		}
		return ['score' => $score, 'reasons' => $reasons];
	}

	/** @param list<FreshRSS_Entry> $entries
	 *  @param array<string|int, int> $rules
	 *  @param array<string, float> $weights
	 *  @return list<numeric-string>
	 */
	public static function order(array $entries, array $rules, array $weights, array $feedRules): array {
		$scores = [];
		$effectiveRules = [];
		foreach ($entries as $entry) {
			$feed = $entry->feedId();
			$effectiveRules[$feed] ??= self::rulesForFeed($rules, $feedRules[$feed] ?? []);
			$scores[] = [
				'id' => $entry->id(),
				'score' => self::assess($entry, $effectiveRules[$feed], $weights)['score'],
			];
		}
		// The input is newest first. PHP's stable sort preserves that order for equal scores.
		usort($scores, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
		return array_column($scores, 'id');
	}
}
