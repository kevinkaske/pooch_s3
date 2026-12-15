<?php
declare(strict_types=1);

namespace PoochS3;

use InvalidArgumentException;

/**
 * Reads $config['s3'] and fills in defaults. For Cloudflare R2:
 *
 *   $config['s3'] = array(
 *       'endpoint'   => env('S3_ENDPOINT'),   // https://<account id>.r2.cloudflarestorage.com
 *       'region'     => 'auto',
 *       'bucket'     => env('S3_BUCKET'),
 *       'access_key' => env('S3_ACCESS_KEY'),
 *       'secret_key' => env('S3_SECRET_KEY'),
 *   );
 *
 * For Amazon S3, use https://s3.<region>.amazonaws.com and the bucket's region.
 */
final class Settings
{
	/** The largest file one PUT request can upload to S3 or R2: 5 GiB. */
	public const MAX_UPLOAD_BYTES = 5368709120;

	/** The longest prefix. New keys add 40 characters, so they fit the 255-character storage_key column in setup/. */
	public const MAX_PREFIX_LENGTH = 200;

	private const DEFAULTS = [
		'endpoint' => '',
		'region' => 'auto',
		'bucket' => '',
		'access_key' => '',
		'secret_key' => '',
		// true: https://endpoint/bucket/key. false: https://bucket.endpoint/key.
		'path_style' => true,
		// Every key this library writes, links or deletes starts with this.
		'prefix' => 'files/',
		// How long download links and upload links last, in seconds.
		'link_ttl' => 300,
		'upload_ttl' => 900,
		// What browsers may upload through prepareUpload(). 'image/*' allows every image type.
		'max_upload_bytes' => 10485760,
		'allowed_types' => ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'],
		// Seconds to wait for the storage service on server-side requests.
		'timeout' => 120,
		// Signs permanent links. At least 32 characters; changing it breaks every permanent link.
		'link_secret' => '',
		// The app's path for permanent links: permanentUrl() returns <address><path>/<token>.
		'permanent_path' => '/files/shared',
	];

	/** @return array<string,mixed> */
	public static function fromConfig(array $config): array
	{
		return self::normalize(is_array($config['s3'] ?? null) ? $config['s3'] : []);
	}

	/**
	 * @param array<string,mixed> $s3 the $config['s3'] array
	 * @return array<string,mixed>
	 */
	public static function normalize(array $s3): array
	{
		$settings = array_merge(self::DEFAULTS, $s3);
		foreach (['endpoint', 'region', 'bucket', 'access_key', 'secret_key', 'prefix', 'link_secret', 'permanent_path'] as $name) {
			$settings[$name] = trim((string) ($settings[$name] ?? ''));
		}
		$settings['endpoint'] = self::endpoint($settings['endpoint']);
		$settings['path_style'] = (bool) $settings['path_style'];
		$settings['configured'] = $settings['endpoint'] !== '' && $settings['bucket'] !== ''
			&& $settings['access_key'] !== '' && $settings['secret_key'] !== '';

		if ($settings['bucket'] !== '' && !preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $settings['bucket'])) {
			throw new InvalidArgumentException('s3 bucket must be a bucket name: 3 to 63 lower-case letters, numbers, dots and hyphens.');
		}
		if (!preg_match('/^[a-z0-9-]+$/', $settings['region'])) {
			throw new InvalidArgumentException("s3 region must be a region name, such as 'auto' for R2 or 'us-east-1'.");
		}
		if ($settings['prefix'] !== '' && !preg_match('#^([A-Za-z0-9._-]+/)+$#', $settings['prefix'])) {
			throw new InvalidArgumentException("s3 prefix must be empty or folder names ending in a slash, such as 'files/'.");
		}
		if (strlen($settings['prefix']) > self::MAX_PREFIX_LENGTH) {
			throw new InvalidArgumentException('s3 prefix can be at most '.self::MAX_PREFIX_LENGTH.' characters.');
		}
		if (preg_match('#(^|/)\.\.?/#', $settings['prefix'])) {
			throw new InvalidArgumentException('s3 prefix can\'t contain . or .. folders.');
		}

		if ($settings['link_secret'] !== '' && strlen($settings['link_secret']) < 32) {
			throw new InvalidArgumentException("s3 link_secret must be at least 32 characters. Make one with php -r 'echo bin2hex(random_bytes(32));'");
		}
		if (!preg_match('#^(/[A-Za-z0-9_-]+)+$#', $settings['permanent_path'])) {
			throw new InvalidArgumentException("s3 permanent_path must be a path such as '/files/shared'.");
		}

		$settings['link_ttl'] = self::integer($settings, 'link_ttl', 1, Signer::MAX_EXPIRES);
		$settings['upload_ttl'] = self::integer($settings, 'upload_ttl', 1, Signer::MAX_EXPIRES);
		$settings['max_upload_bytes'] = self::integer($settings, 'max_upload_bytes', 1, self::MAX_UPLOAD_BYTES);
		$settings['timeout'] = self::integer($settings, 'timeout', 1, 86400);

		$types = [];
		foreach ((array) $settings['allowed_types'] as $type) {
			$type = strtolower(trim((string) $type));
			if (!ContentType::valid($type) && !preg_match('#^[a-z0-9.+-]+/\*$#', $type)) {
				throw new InvalidArgumentException("s3 allowed_types must be content types such as 'image/png' or 'image/*'.");
			}
			$types[] = $type;
		}
		$settings['allowed_types'] = $types;
		return $settings;
	}

	/** scheme://host[:port], with no path. Plain http is only allowed for this computer, for testing. */
	private static function endpoint(string $endpoint): string
	{
		if ($endpoint === '') {
			return '';
		}
		$parts = parse_url(rtrim($endpoint, '/'));
		$valid = is_array($parts) && isset($parts['scheme'], $parts['host'])
			&& !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
			&& ($parts['path'] ?? '') === '';
		if (!$valid) {
			throw new InvalidArgumentException('s3 endpoint must be an address such as https://<account id>.r2.cloudflarestorage.com, with no path.');
		}
		$scheme = strtolower($parts['scheme']);
		$host = strtolower($parts['host']);
		$local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
		if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
			throw new InvalidArgumentException('s3 endpoint must use https://.');
		}
		return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
	}

	private static function integer(array $settings, string $name, int $min, int $max): int
	{
		$value = $settings[$name];
		if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
			throw new InvalidArgumentException("s3 {$name} must be a whole number.");
		}
		$value = (int) $value;
		if ($value < $min || $value > $max) {
			throw new InvalidArgumentException("s3 {$name} must be between {$min} and {$max}.");
		}
		return $value;
	}
}
