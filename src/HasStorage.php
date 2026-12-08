<?php
declare(strict_types=1);

namespace PoochS3;

/**
 * Gives a Pooch controller $this->storage(), built from $config['s3'] the first time it's
 * used. It's protected, so Pooch never routes a URL to it.
 *
 *   class FilesController extends ApplicationController{
 *       use PoochS3\HasStorage;
 *   }
 */
trait HasStorage
{
	private ?Storage $poochS3Storage = null;

	protected function storage(): Storage
	{
		return $this->poochS3Storage ??= Storage::fromConfig();
	}
}
