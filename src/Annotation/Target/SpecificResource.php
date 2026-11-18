<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Target;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\Selector;
use Pcw\Iiif\Presentation\Annotation\Software;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Reference;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * A resource used in a particular way: part of it (selectors), with a CSS class, or for a purpose.
 *
 * As a target it picks out a region, point, shape or time on a Canvas (IIIF Cookbook recipes 0135,
 * 0261); as a body it crops or rotates an image (0040, 0299) or links to another resource (0022,
 * 0258); in a Range it lists an article's regions (0025); as `start` it is a time to start at (0015).
 * As an identifying body it can carry a `label` and a `generator`.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class SpecificResource implements Body
{
    private ?string $id = null;
    /** @var list<Selector> */
    private array $selectors = [];
    private Motivation|string|null $purpose = null;
    private ?string $styleClass = null;
    private ?LanguageMap $label = null;
    private ?Software $generator = null;

    private function __construct(private readonly string|Reference|ContentResource|TextualBody $source)
    {
    }

    /**
     * @param string|Canvas|Reference|ContentResource|TextualBody $source a URI is written as a plain
     *        string; a Canvas or Reference as {id, type}; content and text are embedded in full
     */
    public static function create(string|Canvas|Reference|ContentResource|TextualBody $source): self
    {
        return new self($source instanceof Canvas ? Reference::canvas($source) : $source);
    }

    /**
     * A Canvas source written as {id, type: "Canvas"}, with `partOf` the Manifest if one is given.
     *
     * @param string|null $partOf the id of the Manifest the Canvas belongs to
     */
    public static function forCanvas(Canvas|string $canvas, ?string $partOf = null): self
    {
        return new self(Reference::canvas($canvas, $partOf));
    }

    public function getType(): string
    {
        return 'SpecificResource';
    }

    public function setId(?string $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getSource(): string|Reference|ContentResource|TextualBody
    {
        return $this->source;
    }

    /**
     * The id of the source, whatever form it is given in (null for a TextualBody without one).
     */
    public function getSourceId(): ?string
    {
        return match (true) {
            is_string($this->source) => $this->source,
            $this->source instanceof Reference => $this->source->id,
            default => $this->source->getId(),
        };
    }

    /**
     * Replaces all selectors; null removes them.
     */
    public function setSelector(?Selector $selector): self
    {
        $this->selectors = $selector === null ? [] : [$selector];

        return $this;
    }

    /**
     * Several selectors are alternative ways of selecting the same part.
     */
    public function addSelector(Selector $selector): self
    {
        $this->selectors[] = $selector;

        return $this;
    }

    /**
     * @return list<Selector>
     */
    public function getSelectors(): array
    {
        return $this->selectors;
    }

    public function setPurpose(Motivation|string|null $purpose): self
    {
        $this->purpose = $purpose;

        return $this;
    }

    public function getPurpose(): Motivation|string|null
    {
        return $this->purpose;
    }

    /**
     * A CSS class from the annotation's stylesheet (IIIF Cookbook recipe 0045).
     */
    public function setStyleClass(?string $styleClass): self
    {
        $this->styleClass = $styleClass;

        return $this;
    }

    public function getStyleClass(): ?string
    {
        return $this->styleClass;
    }

    /**
     * A name for the source, e.g. the place an identifying body points to: ['none' => 'Ammanford'].
     * Null or an empty map removes it.
     *
     * @param LanguageInput|null $label
     */
    public function setLabel(LanguageMap|string|array|null $label): self
    {
        $this->label = $label === null ? null : LanguageMap::coerce($label);

        return $this;
    }

    public function getLabel(): ?LanguageMap
    {
        return $this->label;
    }

    /**
     * The software that chose this resource, e.g. the AI model that suggested an entity. Null means
     * a person chose it.
     */
    public function setGenerator(?Software $generator): self
    {
        $this->generator = $generator;

        return $this;
    }

    public function getGenerator(): ?Software
    {
        return $this->generator;
    }
}
