<?php
declare(strict_types=1);

namespace PoochS3;

use RuntimeException;

/**
 * An upload that isn't allowed: a type or size the settings don't allow, or an upload token
 * that's invalid, expired, someone else's, or whose file never arrived. The message is
 * written for the person uploading, so it's safe to show them.
 */
final class Refused extends RuntimeException
{
}
