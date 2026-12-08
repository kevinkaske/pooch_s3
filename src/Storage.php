<?php
declare(strict_types=1);

namespace PoochS3;

use Closure;
use InvalidArgumentException;

/**
 * Private file storage in an Amazon S3 or Cloudflare R2 bucket.
 *
 * - Files are only reachable through links that expire (link()), so the bucket stays private.
 * - Every write is write-once: it sends If-None-Match: *, so the storage service refuses it if
 *   anything is already stored under the key. Nothing this library does replaces a file.
 * - Browsers upload straight to the bucket (prepareUpload(), then confirmUpload()), through a
 *   link that only accepts one file, of the size and type the app approved, at a new random key.
 */
final class Storage
{
	/** How long after an upload link expires its token can still confirm the upload. */
	public const CONFIRM_GRACE = 3600;

	/** @var array<string,mixed> */
	private array $settings;
	private Signer $signer;
	private Closure $clock;

	/**
	 * @param array<string,mixed> $s3 the $config['s3'] array
	 * @param Closure|null $clock returns the current Unix time (for tests)
	 */
	public function __construct(array $s3, ?Closure $clock = null)
	{
		$this->settings = Settings::normalize($s3);
		if (!$this->settings['configured']) {
			throw new StorageException("S3 storage is not configured: set endpoint, bucket, access_key and secret_key in \$config['s3'].");
		}
		$this->signer = new Signer($this->settings['access_key'], $this->settings['secret_key'], $this->settings['region']);
		$this->clock = $clock ?? static fn (): int => time();
	}

	/** Storage for $config['s3']. Without an argument, reads the app's global $config. */
	public static function fromConfig(?array $config = null): self
	{
		$config ??= is_array($GLOBALS['config'] ?? null) ? $GLOBALS['config'] : [];
		return new self(is_array($config['s3'] ?? null) ? $config['s3'] : []);
	}

	/** @return array<string,mixed> the settings in use, without the secret key */
	public function settings(): array
	{
		return array_diff_key($this->settings, ['secret_key' => true]);
	}

	/** A new key nobody can guess, under the prefix. */
	public function newKey(): string
	{
		return Keys::generate($this->settings['prefix'], $this->now());
	}

	// Download links

	/**
	 * A link to the file that works for anyone who has it, until it expires.
	 *
	 * Options:
	 * - ttl: seconds the link lasts (default: link_ttl, at most 7 days)
	 * - filename: the name the browser saves it as
	 * - inline: true to show it in the browser instead of downloading it. Only honored for
	 *   types in ContentType::INLINE_SAFE, passed as `type`; anything else is downloaded, so
	 *   an uploaded HTML or SVG file can never run scripts.
	 * - type: the file's content type, sent with inline files
	 */
	public function link(string $key, array $options = []): string
	{
		Keys::check($key, $this->settings['prefix']);
		$ttl = $options['ttl'] ?? $this->settings['link_ttl'];
		if (!is_int($ttl)) {
			throw new InvalidArgumentException('ttl must be a whole number of seconds.');
		}
		$type = strtolower((string) ($options['type'] ?? ''));
		$inline = !empty($options['inline']) && ContentType::inlineSafe($type);

		$query = ['response-content-disposition' => Disposition::header($options['filename'] ?? null, $inline)];
		if ($inline) {
			$query['response-content-type'] = $type;
		}
		return $this->signer->presign('GET', $this->objectUrl($key), $query, [], $ttl, $this->now());
	}

	// Browser uploads

	/**
	 * Approve one browser upload. The browser PUTs the file to the returned link with the
	 * returned headers, then sends the token back for confirmUpload().
	 *
	 * @param string $type  the file's content type, as the browser reports it
	 * @param int    $size  its size in bytes
	 * @param string $owner who is uploading (your user's id); confirmUpload() must get the same
	 * @throws Refused for a type that isn't in allowed_types, or a size of 0 or over max_upload_bytes
	 */
	public function prepareUpload(string $type, int $size, string $owner = ''): Upload
	{
		$type = strtolower(trim($type));
		if (!ContentType::allowed($type, $this->settings['allowed_types'])) {
			throw new Refused($type === '' ? 'This kind of file can\'t be uploaded.' : 'Files of type '.$type.' can\'t be uploaded.');
		}
		if ($size < 1) {
			throw new Refused('The file is empty.');
		}
		if ($size > $this->settings['max_upload_bytes']) {
			throw new Refused('The file is too large. The limit is '.self::describeBytes($this->settings['max_upload_bytes']).'.');
		}

		$now = $this->now();
		$key = $this->newKey();
		$expiresAt = $now + $this->settings['upload_ttl'];
		$headers = ['Content-Type' => $type, 'If-None-Match' => '*'];
		$url = $this->signer->presign('PUT', $this->objectUrl($key), [],
			$headers + ['Content-Length' => (string) $size], $this->settings['upload_ttl'], $now);
		$token = $this->makeToken(['k' => $key, 't' => $type, 's' => $size, 'o' => $owner, 'e' => $expiresAt]);
		return new Upload($key, $url, $headers, $size, $type, $expiresAt, $token);
	}

	/**
	 * Check that the upload a token describes arrived, for this owner, with the approved size
	 * and type. Store the returned key with your record of the file.
	 *
	 * @throws Refused for a token that isn't valid, is someone else's or has expired, or whose
	 *                 file isn't in the bucket
	 */
	public function confirmUpload(string $token, string $owner = ''): StoredFile
	{
		$data = $this->readToken($token);
		if ($data === null || !hash_equals($data['o'], $owner)) {
			throw new Refused('This upload isn\'t valid. Please try again.');
		}
		if ($this->now() > $data['e'] + self::CONFIRM_GRACE) {
			throw new Refused('This upload has expired. Please try again.');
		}
		$file = $this->info($data['k']);
		if ($file === null) {
			throw new Refused('The file didn\'t finish uploading. Please try again.');
		}
		if ($file->size !== $data['s'] || strtolower($file->type) !== $data['t']) {
			throw new StorageException('The object at '.$data['k'].' doesn\'t match the approved upload ('
				.$file->size.' bytes of '.$file->type.', expected '.$data['s'].' bytes of '.$data['t'].').');
		}
		return $file;
	}

	// Server-side reads and writes

	/**
	 * Store bytes under a new random key (or $key, which must be under the prefix).
	 *
	 * @throws AlreadyExists when something is already stored under $key
	 */
	public function put(string $bytes, string $type, ?string $key = null): StoredFile
	{
		[$key, $type] = $this->writeTarget($key, $type);
		$response = $this->send('PUT', $key, ['Content-Type' => $type, 'If-None-Match' => '*',
			'Content-Length' => (string) strlen($bytes)], hash('sha256', $bytes), $bytes);
		return $this->stored($response, $key, strlen($bytes), $type);
	}

	/**
	 * Store a file from disk, streamed rather than read into memory. Up to 5 GiB.
	 *
	 * @throws AlreadyExists when something is already stored under $key
	 */
	public function putFile(string $path, string $type, ?string $key = null): StoredFile
	{
		[$key, $type] = $this->writeTarget($key, $type);
		$size = is_file($path) ? filesize($path) : false;
		$hash = $size === false ? false : hash_file('sha256', $path);
		if ($size === false || $hash === false) {
			throw new InvalidArgumentException('Can\'t read the file at '.$path.'.');
		}
		if ($size > Settings::MAX_UPLOAD_BYTES) {
			throw new InvalidArgumentException('A file over 5 GiB can\'t be stored in one request.');
		}
		$response = $this->send('PUT', $key, ['Content-Type' => $type, 'If-None-Match' => '*',
			'Content-Length' => (string) $size], $hash, null, $path);
		return $this->stored($response, $key, $size, $type);
	}

	/**
	 * The file's contents.
	 *
	 * @throws NotFound
	 */
	public function get(string $key): string
	{
		$response = $this->send('GET', Keys::check($key, $this->settings['prefix']), []);
		if ($response['status'] !== 200) {
			throw $this->failure('GET', $key, $response);
		}
		return $response['body'];
	}

	/** The file's size and type, or null when nothing is stored under the key. */
	public function info(string $key): ?StoredFile
	{
		$response = $this->send('HEAD', Keys::check($key, $this->settings['prefix']), []);
		if ($response['status'] === 404) {
			return null;
		}
		if ($response['status'] !== 200) {
			throw $this->failure('HEAD', $key, $response);
		}
		$headers = $response['headers'];
		$modified = isset($headers['last-modified']) ? strtotime($headers['last-modified']) : false;
		return new StoredFile($key, (int) ($headers['content-length'] ?? 0), (string) ($headers['content-type'] ?? ''),
			trim((string) ($headers['etag'] ?? ''), '"'), $modified === false ? null : $modified);
	}

	public function exists(string $key): bool
	{
		return $this->info($key) !== null;
	}

	/** Delete the file. Deleting a key that holds nothing isn't an error. */
	public function delete(string $key): void
	{
		$response = $this->send('DELETE', Keys::check($key, $this->settings['prefix']), []);
		if (!in_array($response['status'], [200, 204, 404], true)) {
			throw $this->failure('DELETE', $key, $response);
		}
	}

	// Internals

	private function now(): int
	{
		return ($this->clock)();
	}

	private function objectUrl(string $key): string
	{
		$endpoint = $this->settings['endpoint'];
		if ($this->settings['path_style']) {
			return $endpoint.'/'.$this->settings['bucket'].'/'.Signer::encodePath($key);
		}
		[$scheme, $host] = explode('://', $endpoint, 2);
		return $scheme.'://'.$this->settings['bucket'].'.'.$host.'/'.Signer::encodePath($key);
	}

	/** @return array{string,string} */
	private function writeTarget(?string $key, string $type): array
	{
		$key = $key === null ? $this->newKey() : Keys::check($key, $this->settings['prefix']);
		$type = strtolower(trim($type));
		if (!ContentType::valid($type)) {
			throw new InvalidArgumentException('Give the file\'s content type, such as application/pdf.');
		}
		return [$key, $type];
	}

	private function stored(array $response, string $key, int $size, string $type): StoredFile
	{
		if ($response['status'] !== 200) {
			throw $this->failure('PUT', $key, $response);
		}
		return new StoredFile($key, $size, $type, trim((string) ($response['headers']['etag'] ?? ''), '"'));
	}

	private function failure(string $method, string $key, array $response): StorageException
	{
		$status = $response['status'];
		$code = preg_match('#<Code>([^<]{1,100})</Code>#', $response['body'], $match) ? $match[1] : '';
		$message = 'S3 refused '.$method.' '.$key.': '.($code !== '' ? $code.' ' : '').'(HTTP '.$status.')';
		if ($method === 'PUT' && ($status === 412 || ($status === 409 && $code === 'ConditionalRequestConflict'))) {
			return new AlreadyExists('A file is already stored at '.$key.'. Files can\'t be replaced.', $status, $code);
		}
		if ($status === 404) {
			return new NotFound('No file is stored at '.$key.'.', $status, $code);
		}
		if ($status === 403 && $method === 'HEAD') {
			$message .= '. On Amazon S3, a missing file looks like this unless the access key may also list the bucket (s3:ListBucket).';
		}
		return new StorageException($message, $status, $code);
	}

	/**
	 * @param array<string,string> $headers
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private function send(string $method, string $key, array $headers, string $payloadHash = Signer::EMPTY_PAYLOAD,
		?string $body = null, ?string $file = null): array
	{
		$url = $this->objectUrl($key);
		$lines = ['Expect:'];
		foreach ($this->signer->signHeaders($method, $url, $headers, $payloadHash, $this->now()) as $name => $value) {
			$lines[] = $name.': '.$value;
		}

		$responseHeaders = [];
		$curl = curl_init($url);
		$options = [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => $lines,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
			CURLOPT_CONNECTTIMEOUT => min(10, $this->settings['timeout']),
			CURLOPT_TIMEOUT => $this->settings['timeout'],
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
				$parts = explode(':', $line, 2);
				if (count($parts) === 2) {
					$responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return strlen($line);
			},
		];
		if ($method === 'HEAD') {
			$options[CURLOPT_NOBODY] = true;
		}
		$handle = null;
		if ($file !== null) {
			$handle = fopen($file, 'rb');
			if ($handle === false) {
				throw new InvalidArgumentException('Can\'t read the file at '.$file.'.');
			}
			$options[CURLOPT_UPLOAD] = true;
			$options[CURLOPT_INFILE] = $handle;
			$options[CURLOPT_INFILESIZE] = (int) $headers['Content-Length'];
		} elseif ($body !== null) {
			$options[CURLOPT_POSTFIELDS] = $body;
		}
		curl_setopt_array($curl, $options);
		$responseBody = curl_exec($curl);
		$status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		$error = curl_error($curl);
		if (is_resource($handle)) {
			fclose($handle);
		}
		if ($responseBody === false) {
			throw new StorageException('Could not reach the storage service for '.$method.' '.$key.': '.$error);
		}
		return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string) $responseBody];
	}

	/** @param array{k:string,t:string,s:int,o:string,e:int} $data */
	private function makeToken(array $data): string
	{
		$payload = self::base64url(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		return $payload.'.'.self::base64url(hash_hmac('sha256', $payload, $this->tokenKey(), true));
	}

	/** @return array{k:string,t:string,s:int,o:string,e:int}|null */
	private function readToken(string $token): ?array
	{
		$parts = explode('.', $token);
		if (count($parts) !== 2 || strlen($token) > 4096) {
			return null;
		}
		$expected = self::base64url(hash_hmac('sha256', $parts[0], $this->tokenKey(), true));
		if (!hash_equals($expected, $parts[1])) {
			return null;
		}
		$data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
		$valid = is_array($data) && is_string($data['k'] ?? null) && is_string($data['t'] ?? null)
			&& is_int($data['s'] ?? null) && is_string($data['o'] ?? null) && is_int($data['e'] ?? null);
		if (!$valid) {
			return null;
		}
		try {
			Keys::check($data['k'], $this->settings['prefix']);
		} catch (InvalidArgumentException) {
			return null;
		}
		return $data;
	}

	/** Upload tokens are signed with a key derived from the secret key, so changing it voids them. */
	private function tokenKey(): string
	{
		return hash_hmac('sha256', 'pooch_s3 upload token|'.$this->settings['bucket'], $this->settings['secret_key'], true);
	}

	private static function base64url(string $bytes): string
	{
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	private static function describeBytes(int $bytes): string
	{
		foreach (['GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $size) {
			if ($bytes >= $size) {
				return rtrim(rtrim(number_format($bytes / $size, 1), '0'), '.').' '.$unit;
			}
		}
		return $bytes.' bytes';
	}
}
