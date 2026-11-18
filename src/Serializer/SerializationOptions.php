<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Serializer;

final readonly class SerializationOptions
{
    /**
     * @param bool $embedAnnotations write `annotations` pages in full (true) or as {id, type} references (false)
     * @param bool $strict validate first and throw InvalidResourceException on any error
     * @param bool $pretty pretty-print the JSON
     * @param bool $includeContext add `@context` to the top-level resource
     */
    public function __construct(
        public bool $embedAnnotations = false,
        public bool $strict = false,
        public bool $pretty = false,
        public bool $includeContext = true,
    ) {
    }

    public function with(
        ?bool $embedAnnotations = null,
        ?bool $strict = null,
        ?bool $pretty = null,
        ?bool $includeContext = null,
    ): self {
        return new self(
            $embedAnnotations ?? $this->embedAnnotations,
            $strict ?? $this->strict,
            $pretty ?? $this->pretty,
            $includeContext ?? $this->includeContext,
        );
    }
}
