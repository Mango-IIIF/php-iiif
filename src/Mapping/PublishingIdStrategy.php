<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

/**
 * IDs for publishing collections and advertising Content Search, in addition to item IDs.
 */
interface PublishingIdStrategy extends IdStrategy
{
    public function collection(string|int $item): string;

    public function search(string|int $item): string;

    public function autocomplete(string|int $item): string;
}
