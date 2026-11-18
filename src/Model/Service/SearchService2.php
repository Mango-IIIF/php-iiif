<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

/**
 * Where a resource's annotations can be searched: IIIF Content Search API 2.0. Nest an
 * AutoCompleteService2 in it for query suggestions.
 */
final class SearchService2 extends AbstractService
{
    public static function create(string $id): self
    {
        return new self($id);
    }

    public function getType(): string
    {
        return 'SearchService2';
    }
}
