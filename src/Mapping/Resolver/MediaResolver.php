<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping\Resolver;

interface MediaResolver
{
    /** @param array<string, mixed> $reference */
    public function resolve(string $field, array $reference): ?MediaResult;
}
