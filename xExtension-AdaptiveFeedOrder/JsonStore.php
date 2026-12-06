<?php
declare(strict_types=1);

/** Per-user JSON documents with atomic writes and serialized read-modify-write operations. */
final class AdaptiveFeedOrderJsonStore {
	public function __construct(private string $directory, private string $name) {
	}

	public function read(): ?array {
		$file = $this->directory . '/' . $this->name . '.json';
		if (!is_file($file)) {
			return null;
		}
		$content = file_get_contents($file);
		$data = $content === false ? null : json_decode($content, true);
		if (!is_array($data)) {
			throw new RuntimeException("Could not read {$this->name}.");
		}
		return $data;
	}

	/** @param callable(?array): array $update */
	public function update(callable $update): array {
		if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
			throw new RuntimeException('Could not create the Adaptive Feed Order data directory.');
		}
		$lock = fopen($this->directory . '/' . $this->name . '.lock', 'c');
		if ($lock === false) {
			throw new RuntimeException("Could not open the {$this->name} lock.");
		}
		$temp = false;
		try {
			if (!flock($lock, LOCK_EX)) {
				throw new RuntimeException("Could not lock {$this->name}.");
			}
			clearstatcache();
			$current = $this->read();
			$next = $update($current);
			if ($next !== $current) {
				$json = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
				$temp = tempnam($this->directory, $this->name . '-');
				if ($temp === false || file_put_contents($temp, $json) !== strlen($json)
						|| !rename($temp, $this->directory . '/' . $this->name . '.json')) {
					throw new RuntimeException("Could not save {$this->name}.");
				}
				$temp = false;
			}
			return $next;
		} finally {
			if ($temp !== false) {
				unlink($temp);
			}
			fclose($lock);
		}
	}
}
