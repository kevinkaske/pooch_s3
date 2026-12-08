<?php
declare(strict_types=1);

namespace PoochS3;

use InvalidArgumentException;

/**
 * AWS Signature Version 4, which Amazon S3, Cloudflare R2 and other S3-compatible services
 * all use. Signs a request with an Authorization header, or as a presigned URL that expires.
 *
 * Every header passed in is signed, so the storage service refuses the request unless it
 * sends that header with exactly that value. pooch_s3 relies on this: an upload link signs
 * the file's size, its type and If-None-Match: *.
 */
final class Signer
{
	public const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';
	public const EMPTY_PAYLOAD = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
	/** The longest a presigned URL can last: 7 days. */
	public const MAX_EXPIRES = 604800;

	public function __construct(
		private string $accessKey,
		private string $secretKey,
		private string $region,
		private string $service = 's3',
	) {
	}

	/**
	 * A URL anyone can use for $expires seconds, for this one method and path.
	 *
	 * @param string $url     scheme://host[:port]/path, with the path already encoded
	 * @param array<string,string> $query   query parameters to add, not encoded
	 * @param array<string,string> $headers headers the request must send with these exact values
	 */
	public function presign(string $method, string $url, array $query, array $headers, int $expires, int $now): string
	{
		if ($expires < 1 || $expires > self::MAX_EXPIRES) {
			throw new InvalidArgumentException('A presigned URL must last between 1 second and 7 days.');
		}
		[$origin, $host, $path] = self::splitUrl($url);
		foreach (array_keys($query) as $name) {
			if (stripos((string) $name, 'x-amz-') === 0) {
				throw new InvalidArgumentException('Query parameters starting with X-Amz- are added by the signer.');
			}
		}

		$amzDate = gmdate('Ymd\THis\Z', $now);
		$scope = $this->scope($amzDate);
		$headers = self::normalizeHeaders(['host' => $host] + $headers);
		$query['X-Amz-Algorithm'] = 'AWS4-HMAC-SHA256';
		$query['X-Amz-Credential'] = $this->accessKey.'/'.$scope;
		$query['X-Amz-Date'] = $amzDate;
		$query['X-Amz-Expires'] = (string) $expires;
		$query['X-Amz-SignedHeaders'] = implode(';', array_keys($headers));

		$canonical = self::canonicalRequest($method, $path, $query, $headers, self::UNSIGNED_PAYLOAD);
		return $origin.$path.'?'.self::canonicalQuery($query).'&X-Amz-Signature='.$this->signature($amzDate, $scope, $canonical);
	}

	/**
	 * The headers to send for a request signed with an Authorization header: $headers plus
	 * Host, X-Amz-Date, X-Amz-Content-Sha256 and Authorization.
	 *
	 * @param array<string,string> $headers
	 * @return array<string,string>
	 */
	public function signHeaders(string $method, string $url, array $headers, string $payloadHash, int $now): array
	{
		[, $host, $path] = self::splitUrl($url);
		$amzDate = gmdate('Ymd\THis\Z', $now);
		$scope = $this->scope($amzDate);
		$headers = self::normalizeHeaders($headers + [
			'host' => $host,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
		]);
		$signedHeaders = implode(';', array_keys($headers));
		$canonical = self::canonicalRequest($method, $path, [], $headers, $payloadHash);
		$headers['authorization'] = 'AWS4-HMAC-SHA256 Credential='.$this->accessKey.'/'.$scope
			.',SignedHeaders='.$signedHeaders.',Signature='.$this->signature($amzDate, $scope, $canonical);
		return $headers;
	}

	/** Query parameters encoded and sorted the way SigV4 requires. */
	public static function canonicalQuery(array $query): string
	{
		$pairs = [];
		foreach ($query as $name => $value) {
			$pairs[] = [rawurlencode((string) $name), rawurlencode((string) $value)];
		}
		usort($pairs, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));
		return implode('&', array_map(static fn (array $pair): string => $pair[0].'='.$pair[1], $pairs));
	}

	/** An object key as a URL path: each part between slashes encoded. */
	public static function encodePath(string $key): string
	{
		return implode('/', array_map('rawurlencode', explode('/', $key)));
	}

	private function scope(string $amzDate): string
	{
		return substr($amzDate, 0, 8).'/'.$this->region.'/'.$this->service.'/aws4_request';
	}

	private function signature(string $amzDate, string $scope, string $canonical): string
	{
		$stringToSign = "AWS4-HMAC-SHA256\n".$amzDate."\n".$scope."\n".hash('sha256', $canonical);
		$key = hash_hmac('sha256', substr($amzDate, 0, 8), 'AWS4'.$this->secretKey, true);
		$key = hash_hmac('sha256', $this->region, $key, true);
		$key = hash_hmac('sha256', $this->service, $key, true);
		$key = hash_hmac('sha256', 'aws4_request', $key, true);
		return hash_hmac('sha256', $stringToSign, $key);
	}

	/** @param array<string,string> $headers lower-case names, sorted */
	private static function canonicalRequest(string $method, string $path, array $query, array $headers, string $payloadHash): string
	{
		$lines = '';
		foreach ($headers as $name => $value) {
			$lines .= $name.':'.$value."\n";
		}
		return $method."\n".$path."\n".self::canonicalQuery($query)."\n".$lines."\n"
			.implode(';', array_keys($headers))."\n".$payloadHash;
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,string> lower-case names, sorted, values trimmed
	 */
	private static function normalizeHeaders(array $headers): array
	{
		$normalized = [];
		foreach ($headers as $name => $value) {
			$name = strtolower(trim((string) $name));
			$value = (string) $value;
			if (!preg_match('/^[a-z0-9-]+$/', $name) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
				throw new InvalidArgumentException('Headers to sign must have plain names and no control characters.');
			}
			$normalized[$name] = preg_replace('/ +/', ' ', trim($value));
		}
		ksort($normalized, SORT_STRING);
		return $normalized;
	}

	/** @return array{string,string,string} origin, Host header value, encoded path */
	private static function splitUrl(string $url): array
	{
		$parts = parse_url($url);
		if (!isset($parts['scheme'], $parts['host']) || isset($parts['query']) || isset($parts['fragment'])) {
			throw new InvalidArgumentException('Pass the URL as scheme://host/path, with the query separately.');
		}
		$host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
		$path = $parts['path'] ?? '/';
		return [$parts['scheme'].'://'.$host, $host, $path === '' ? '/' : $path];
	}
}
