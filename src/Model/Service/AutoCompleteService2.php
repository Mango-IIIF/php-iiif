<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

/**
 * Query suggestions for a search (IIIF Content Search API 2.0), nested in a SearchService2.
 */
final class AutoCompleteService2 extends AbstractService
{
    public static function create(string $id): self
    {
        return new self($id);
    }

    public function getType(): string
    {
        return 'AutoCompleteService2';
    }
}
