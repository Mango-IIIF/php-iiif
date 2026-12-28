<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * A section of a Manifest, e.g. a chapter, an act or a track. The top-level Ranges in
 * `structures` form the table of contents (IIIF Cookbook recipe 0026).
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class Range extends Resource
{
    use NavigationProperties;
    use ViewingDirectionProperty;

    /** @var list<Range|CanvasSegment|SpecificResource> */
    private array $items = [];
    private string|SpecificResource|null $start = null;
    private ?AnnotationCollection $supplementary = null;

    private function __construct(string $id, private readonly ?IdSequence $ids)
    {
        $this->id = $id;
    }

    /**
     * A Range with your own id. Add sub-ranges with addItem(); addChapter() needs a numbered Range.
     *
     * @param LanguageInput|null $label
     */
    public static function create(string $id, LanguageMap|string|array|null $label = null): self
    {
        return (new self($id, null))->setLabel($label);
    }

    /**
     * A Range that numbers itself and its chapters from $ids: "{base}/1" for this Range,
     * then "{base}/2", "{base}/3", … for each addChapter() call, at any depth.
     *
     * @param IdSequence|string $ids a sequence, or the base to start a new one from
     * @param LanguageInput|null $label
     */
    public static function numbered(IdSequence|string $ids, LanguageMap|string|array|null $label = null): self
    {
        $ids = is_string($ids) ? IdSequence::create($ids) : $ids;

        return (new self($ids->next(), $ids))->setLabel($label);
    }

    public function getType(): string
    {
        return 'Range';
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    /**
     * Adds a sub-range, a Canvas (or a stretch of time on one), or part of a Canvas picked out by
     * a SpecificResource with a selector (e.g. an article's regions, IIIF Cookbook recipe 0025).
     */
    public function addItem(Range|CanvasSegment|SpecificResource $item): self
    {
        $this->items[] = $item;

        return $this;
    }

    /**
     * Adds a Canvas, or the part of it from $start to $end seconds, to this Range.
     */
    public function addCanvas(Canvas|string $canvas, ?float $start = null, ?float $end = null): self
    {
        return $this->addItem(CanvasSegment::create($canvas, $start, $end));
    }

    /**
     * Adds a numbered sub-range and returns it (not this Range), so you can add chapters to it in turn.
     *
     * Give a Canvas to make the chapter point at it, or at the part from $start to $end seconds;
     * leave it out for a chapter that only groups other chapters.
     *
     * @param LanguageInput $label
     */
    public function addChapter(
        LanguageMap|string|array $label,
        Canvas|string|null $canvas = null,
        ?float $start = null,
        ?float $end = null,
    ): self {
        if ($this->ids === null) {
            throw new InvalidArgumentException('addChapter() needs a Range from Range::numbered() or Manifest::addTableOfContents(); use addItem() with your own ids instead');
        }
        $chapter = self::numbered($this->ids, $label);
        if ($canvas !== null) {
            $chapter->addCanvas($canvas, $start, $end);
        } elseif ($start !== null || $end !== null) {
            throw new InvalidArgumentException('A chapter start or end needs a Canvas');
        }
        $this->addItem($chapter);

        return $chapter;
    }

    /**
     * @return list<Range|CanvasSegment|SpecificResource>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * Sub-ranges only.
     *
     * @return list<Range>
     */
    public function getRanges(): array
    {
        return array_values(array_filter($this->items, static fn (Range|CanvasSegment|SpecificResource $item): bool => $item instanceof self));
    }

    /**
     * The Canvas (or point within one) a client should start at when entering this Range.
     */
    public function setStart(Canvas|SpecificResource|string|null $start): self
    {
        $this->start = $start instanceof Canvas ? $start->getId() : $start;

        return $this;
    }

    public function getStart(): string|SpecificResource|null
    {
        return $this->start;
    }

    /**
     * An AnnotationCollection containing supplementary annotations for this Range (e.g. text
     * associated with a Range in IIIF Presentation 3.0).
     */
    public function setSupplementary(AnnotationCollection|string|null $supplementary): self
    {
        $this->supplementary = is_string($supplementary)
            ? AnnotationCollection::create($supplementary)
            : $supplementary;

        return $this;
    }

    public function getSupplementary(): ?AnnotationCollection
    {
        return $this->supplementary;
    }

    /**
     * @return array{id: string, type: string}
     */
    public function reference(): array
    {
        return ['id' => $this->getId(), 'type' => 'Range'];
    }
}
