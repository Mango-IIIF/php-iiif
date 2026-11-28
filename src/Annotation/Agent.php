<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation;

/**
 * The person responsible for an annotation, as a Web Annotation creator.
 */
final class Agent
{
    private function __construct(
        public readonly string $id,
        public readonly ?string $name,
    ) {
    }

    public static function person(string $id, ?string $name = null): self
    {
        return new self($id, $name);
    }
}
