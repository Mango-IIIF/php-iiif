<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Exception;

/**
 * A value that can never be valid, e.g. a bad language code, rights URI or dimension.
 *
 * Extends the SPL exception, so `catch (\InvalidArgumentException)` works too.
 */
class InvalidArgumentException extends \InvalidArgumentException implements IiifException
{
}
