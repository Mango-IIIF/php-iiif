<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping\Resolver;

use Pcw\Iiif\Presentation\Value\LanguageMap;

interface TermResolver
{
    /** @param array<string, mixed> $reference */
    public function label(array $reference): ?LanguageMap;
}
