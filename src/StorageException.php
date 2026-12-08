<?php
declare(strict_types=1);

namespace PoochS3;

use RuntimeException;

/** The storage service couldn't be reached, or refused a request. Log it; don't show it to visitors. */
class StorageException extends RuntimeException
{
	public function __construct(string $message, public readonly int $status = 0, public readonly string $errorCode = '')
	{
		parent::__construct($message, $status);
	}
}
