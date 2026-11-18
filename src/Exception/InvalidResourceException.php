<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Exception;

use Pcw\Iiif\Presentation\Validation\Violation;

/**
 * Thrown by strict serialisation when the validator reports errors.
 */
final class InvalidResourceException extends \RuntimeException implements IiifException
{
    /**
     * @param non-empty-list<Violation> $violations
     */
    public function __construct(private readonly array $violations)
    {
        $first = $violations[0];
        parent::__construct(sprintf(
            'Resource is invalid (%d error%s). First: %s: %s',
            count($violations),
            count($violations) === 1 ? '' : 's',
            $first->path === '' ? '(root)' : $first->path,
            $first->message,
        ));
    }

    /**
     * @return non-empty-list<Violation>
     */
    public function violations(): array
    {
        return $this->violations;
    }
}
