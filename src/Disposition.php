<?php
declare(strict_types=1);

namespace PoochS3;

/** The Content-Disposition header a download link asks the storage service to send. */
final class Disposition
{
	/**
	 * "attachment" (download) or "inline" (show in the browser), with the file name in both
	 * forms browsers read (RFC 6266): plain ASCII, and UTF-8 for any other characters.
	 */
	public static function header(?string $filename, bool $inline): string
	{
		$type = $inline ? 'inline' : 'attachment';
		$name = self::clean((string) $filename);
		if ($name === '') {
			return $type;
		}
		$ascii = preg_replace('/[^\x20-\x7e]|["\\\\%]/u', '_', $name);
		return $type.'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($name);
	}

	/** The name without folders, control characters, or more than 200 characters. */
	private static function clean(string $name): string
	{
		if (!preg_match('//u', $name)) {
			$name = preg_replace('/[^\x20-\x7e]/', '_', $name);
		}
		$name = str_replace(['/', '\\'], '_', $name);
		$name = trim(preg_replace('/[\x00-\x1f\x7f]|\p{Cc}|\p{Cf}/u', '', $name), " .\t");
		if (strlen($name) > 200) {
			$name = preg_replace('/^(.{0,200})(?:.*)$/us', '$1', $name);
		}
		return $name;
	}
}
