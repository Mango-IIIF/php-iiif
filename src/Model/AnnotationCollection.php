<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * A set of annotations split over several AnnotationPages, e.g. OCR layout for a whole newspaper
 * issue (IIIF Cookbook recipe 0309). Pages point at it with AnnotationPage::setPartOf(), and it is
 * written there as {id, type} plus whatever label, total, first and last it has.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class AnnotationCollection extends Resource
{
    private ?int $total = null;
    private ?string $first = null;
    private ?string $last = null;
    private ?int $pageSize = null;
    /** @var (\Closure(int): string)|null */
    private ?\Closure $pageId = null;

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /**
     * @param LanguageInput|null $label
     */
    public static function create(string $id, LanguageMap|string|array|null $label = null): self
    {
        return (new self($id))->setLabel($label);
    }

    /**
     * A collection of $total annotations in pages of $pageSize, with `first` and `last` set.
     * Build each page with page().
     *
     * @param LanguageInput|null $label
     * @param callable(int): string $pageId the id of page $n (counting from 1)
     */
    public static function paged(string $id, LanguageMap|string|array|null $label, int $total, int $pageSize, callable $pageId): self
    {
        if ($total < 0) {
            throw new InvalidArgumentException(sprintf('AnnotationCollection total must be 0 or more, %d given', $total));
        }
        if ($pageSize <= 0) {
            throw new InvalidArgumentException(sprintf('AnnotationCollection page size must be greater than 0, %d given', $pageSize));
        }
        $collection = self::create($id, $label)->setTotal($total);
        $collection->pageSize = $pageSize;
        $collection->pageId = \Closure::fromCallable($pageId);

        return $collection->setFirst($pageId(1))->setLast($pageId($collection->pageCount()));
    }

    public function getType(): string
    {
        return 'AnnotationCollection';
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    /**
     * The number of annotations across all pages.
     */
    public function setTotal(?int $total): self
    {
        if ($total !== null && $total < 0) {
            throw new InvalidArgumentException(sprintf('AnnotationCollection total must be 0 or more, %d given', $total));
        }
        $this->total = $total;

        return $this;
    }

    public function getTotal(): ?int
    {
        return $this->total;
    }

    public function setFirst(AnnotationPage|string|null $page): self
    {
        $this->first = $page instanceof AnnotationPage ? $page->getId() : $page;

        return $this;
    }

    /**
     * @return string|null the id of the first page
     */
    public function getFirst(): ?string
    {
        return $this->first;
    }

    public function setLast(AnnotationPage|string|null $page): self
    {
        $this->last = $page instanceof AnnotationPage ? $page->getId() : $page;

        return $this;
    }

    /**
     * @return string|null the id of the last page
     */
    public function getLast(): ?string
    {
        return $this->last;
    }

    /**
     * The number of pages (at least 1) of a collection from paged().
     */
    public function pageCount(): int
    {
        if ($this->pageSize === null) {
            throw new InvalidArgumentException('pageCount() needs an AnnotationCollection from AnnotationCollection::paged()');
        }

        return max(1, (int) ceil(($this->total ?? 0) / $this->pageSize));
    }

    /**
     * Page $n (counting from 1) of a collection from paged(), with id, partOf, startIndex, next
     * and prev set. Add its annotations with addItem().
     */
    public function page(int $n): AnnotationPage
    {
        $count = $this->pageCount();
        $pageId = $this->pageId;
        if ($pageId === null || $this->pageSize === null || $n < 1 || $n > $count) {
            throw new InvalidArgumentException(sprintf('Page %d is out of range; this collection has pages 1 to %d', $n, $count));
        }

        return AnnotationPage::create($pageId($n))
            ->setPartOf($this)
            ->setStartIndex(($n - 1) * $this->pageSize)
            ->setPrev($n > 1 ? $pageId($n - 1) : null)
            ->setNext($n < $count ? $pageId($n + 1) : null);
    }
}
