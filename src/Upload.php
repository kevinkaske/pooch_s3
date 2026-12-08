<?php
declare(strict_types=1);

namespace PoochS3;

/**
 * A prepared browser upload: one PUT of one file, of exactly this size and type, to a new
 * key. The link expires, and it can't replace a file: it only works while nothing is stored
 * under the key, so once the upload succeeds, every later use of the link is refused.
 */
final class Upload
{
	/** @param array<string,string> $headers headers the browser must send with the PUT */
	public function __construct(
		public readonly string $key,
		public readonly string $url,
		public readonly array $headers,
		public readonly int $size,
		public readonly string $type,
		public readonly int $expiresAt,
		public readonly string $token,
	) {
	}

	/**
	 * What the browser needs, ready for json(): PUT the file to `url` with `headers`, then send
	 * `token` back to the app so it can confirm the upload.
	 *
	 * @return array{url:string,method:string,headers:array<string,string>,token:string,expires_at:int}
	 */
	public function toArray(): array
	{
		return [
			'url' => $this->url,
			'method' => 'PUT',
			'headers' => $this->headers,
			'token' => $this->token,
			'expires_at' => $this->expiresAt,
		];
	}
}
