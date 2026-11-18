<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

/**
 * Hands out numbered ids under a base: "{base}/1", "{base}/2", …
 * Used to number the Ranges of a table of contents in the order they're added.
 */
final class IdSequence
{
    private int $count = 0;

    private function __construct(private readonly string $base)
    {
    }

    public static function create(string $base): self
    {
        return new self(rtrim($base, '/'));
    }

    public function next(): string
    {
        return $this->base . '/' . ++$this->count;
    }

    public function count(): int
    {
        return $this->count;
    }
}
