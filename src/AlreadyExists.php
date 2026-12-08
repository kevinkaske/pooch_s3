<?php
declare(strict_types=1);

namespace PoochS3;

/** A write found an object already stored under the key. The stored object is unchanged. */
final class AlreadyExists extends StorageException
{
}
