<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping\Resolver;

interface RightsResolver
{
    /** @param array<string, mixed> $entity */
    public function resolve(array $entity): RightsResult;
}
