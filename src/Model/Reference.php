<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

/**
 * A pointer to a resource described elsewhere, written as {id, type} with an optional `partOf`:
 * e.g. a Canvas in another Manifest as an annotation target (IIIF Cookbook recipes 0485 and 0540).
 */
final class Reference
{
    /** @var list<LinkedResource> */
    private array $partOf = [];

    private function __construct(public readonly string $id, public readonly string $type)
    {
    }

    public static function create(string $id, string $type): self
    {
        return new self($id, $type);
    }

    /**
     * @param string|null $partOf the id of the Manifest the Canvas belongs to
     */
    public static function canvas(Canvas|string $canvas, ?string $partOf = null): self
    {
        $reference = new self($canvas instanceof Canvas ? $canvas->getId() : $canvas, 'Canvas');

        return $partOf === null ? $reference : $reference->addPartOf($partOf);
    }

    public function addPartOf(string $id, string $type = 'Manifest'): self
    {
        $this->partOf[] = LinkedResource::create($id, $type);

        return $this;
    }

    /**
     * @return list<LinkedResource>
     */
    public function getPartOf(): array
    {
        return $this->partOf;
    }
}
