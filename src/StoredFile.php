<?php
declare(strict_types=1);

namespace PoochS3;

/** An object in the bucket. */
final class StoredFile
{
	public function __construct(
		public readonly string $key,
		public readonly int $size,
		public readonly string $type,
		public readonly string $etag = '',
		public readonly ?int $lastModified = null,
	) {
	}

	/** @return array{key:string,size:int,type:string} */
	public function toArray(): array
	{
		return ['key' => $this->key, 'size' => $this->size, 'type' => $this->type];
	}
}
