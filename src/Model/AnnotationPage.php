<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

final class AnnotationPage extends Resource
{
    /** @var list<Annotation> */
    private array $items = [];
    private ?AnnotationCollection $collection = null;
    private ?string $next = null;
    private ?string $prev = null;
    private ?int $startIndex = null;
    private ?bool $embedded = null;

    private function __construct(?string $id)
    {
        $this->id = $id;
    }

    /**
     * @param string|null $id required if the page is referenced or served on its own
     */
    public static function create(?string $id = null): self
    {
        return new self($id);
    }

    public function getType(): string
    {
        return 'AnnotationPage';
    }

    public function addItem(Annotation $annotation): self
    {
        $this->items[] = $annotation;

        return $this;
    }

    /**
     * @param iterable<Annotation> $annotations
     */
    public function addItems(iterable $annotations): self
    {
        foreach ($annotations as $annotation) {
            $this->addItem($annotation);
        }

        return $this;
    }

    /**
     * @return list<Annotation>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * Always write this page in full inside the resource that lists it in `annotations`, whatever
     * SerializationOptions::$embedAnnotations says. For pages with no URL of their own, such as a
     * transcript's supplementing page.
     */
    public function embedded(): self
    {
        $this->embedded = true;

        return $this;
    }

    /**
     * Always write this page as an {id, type} reference inside the resource that lists it in
     * `annotations`, whatever SerializationOptions::$embedAnnotations says. For pages served at
     * their own URL. Serialising the page itself still writes it in full.
     */
    public function referenced(): self
    {
        if ($this->id === null) {
            throw new InvalidArgumentException('A referenced AnnotationPage needs an id');
        }
        $this->embedded = false;

        return $this;
    }

    /**
     * Go back to following SerializationOptions::$embedAnnotations.
     */
    public function embedAsConfigured(): self
    {
        $this->embedded = null;

        return $this;
    }

    /**
     * true: always embedded; false: always referenced; null: as SerializationOptions::$embedAnnotations says.
     */
    public function getEmbedding(): ?bool
    {
        return $this->embedded;
    }

    /**
     * The AnnotationCollection this page is one of, written first in `partOf` (IIIF Cookbook recipe 0309).
     */
    public function setPartOf(?AnnotationCollection $collection): self
    {
        $this->collection = $collection;

        return $this;
    }

    public function getAnnotationCollection(): ?AnnotationCollection
    {
        return $this->collection;
    }

    public function setNext(AnnotationPage|string|null $page): self
    {
        $this->next = $page instanceof self ? $page->getId() : $page;

        return $this;
    }

    public function getNext(): ?string
    {
        return $this->next;
    }

    public function setPrev(AnnotationPage|string|null $page): self
    {
        $this->prev = $page instanceof self ? $page->getId() : $page;

        return $this;
    }

    public function getPrev(): ?string
    {
        return $this->prev;
    }

    /**
     * The position of this page's first annotation in the whole collection, counting from 0.
     */
    public function setStartIndex(?int $index): self
    {
        if ($index !== null && $index < 0) {
            throw new InvalidArgumentException(sprintf('AnnotationPage startIndex must be 0 or more, %d given', $index));
        }
        $this->startIndex = $index;

        return $this;
    }

    public function getStartIndex(): ?int
    {
        return $this->startIndex;
    }
}
