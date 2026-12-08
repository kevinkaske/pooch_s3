<?php
declare(strict_types=1);

namespace PoochS3;

use InvalidArgumentException;

/** Object keys: new random ones, and checks on keys passed in. */
final class Keys
{
	/** A new key nobody can guess: the prefix, the year and month, and 128 random bits. */
	public static function generate(string $prefix, int $now): string
	{
		return $prefix.gmdate('Y/m/', $now).bin2hex(random_bytes(16));
	}

	/**
	 * Refuses a key that's outside the prefix, or that has anything but letters, numbers,
	 * dots, hyphens, underscores and slashes, empty parts, or . and .. parts. So a key from
	 * a database row or a form can never reach another part of the bucket.
	 */
	public static function check(string $key, string $prefix): string
	{
		$valid = strlen($key) <= 1024
			&& preg_match('#^[A-Za-z0-9._/-]+$#', $key)
			&& str_starts_with($key, $prefix)
			&& strlen($key) > strlen($prefix);
		if ($valid) {
			foreach (explode('/', $key) as $part) {
				if ($part === '' || $part === '.' || $part === '..') {
					$valid = false;
				}
			}
		}
		if (!$valid) {
			throw new InvalidArgumentException('Not a storage key this app can use. Keys start with the s3 prefix and use only letters, numbers, ".", "-", "_" and "/".');
		}
		return $key;
	}
}
