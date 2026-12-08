<?php
declare(strict_types=1);

namespace PoochS3;

/** Checks content types and decides which ones are safe to show in the browser. */
final class ContentType
{
	/**
	 * Types a download link may show in the browser instead of downloading. Anything else
	 * (HTML, SVG, JavaScript, XML...) could run scripts, so it's always downloaded.
	 */
	public const INLINE_SAFE = [
		'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif',
		'application/pdf',
		'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav',
		'video/mp4', 'video/webm', 'video/ogg',
	];

	/** A plain type/subtype, with no parameters. */
	public static function valid(string $type): bool
	{
		return (bool) preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}$#', $type);
	}

	public static function inlineSafe(string $type): bool
	{
		return in_array(strtolower($type), self::INLINE_SAFE, true);
	}

	/** @param list<string> $allowed exact types, or 'image/*' for every image type */
	public static function allowed(string $type, array $allowed): bool
	{
		if (!self::valid($type)) {
			return false;
		}
		foreach ($allowed as $entry) {
			if ($entry === $type || (str_ends_with($entry, '/*') && str_starts_with($type, substr($entry, 0, -1)))) {
				return true;
			}
		}
		return false;
	}
}
