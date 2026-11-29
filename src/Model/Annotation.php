<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Annotation\Agent as CreatorAgent;
use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Software;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Value\TimeMode;

/**
 * A W3C Web Annotation as used by IIIF.
 *
 * Bodies are content resources, Choices, TextualBodies, SpecificResources or GeoJSON Features.
 * Targets are Canvas URIs (optionally with a fragment), Canvases, SpecificResources or References.
 */
final class Annotation extends Resource
{
    /** @var list<Motivation|string> */
    private array $motivations = [];
    /** @var list<Body> */
    private array $bodies = [];
    /** @var list<Canvas|SpecificResource|Reference|string> */
    private array $targets = [];
    private ?string $stylesheet = null;
    private bool $inlineStylesheet = false;
    private ?TimeMode $timeMode = null;
    private CreatorAgent|string|null $creator = null;
    private ?Software $generator = null;
    private ?\DateTimeImmutable $created = null;
    private ?\DateTimeImmutable $modified = null;
    private ?string $status = null;

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /**
     * @param Motivation|string $motivation a string for custom motivations
     */
    public static function create(string $id, Motivation|string $motivation): self
    {
        return (new self($id))->addMotivation($motivation);
    }

    public function getType(): string
    {
        return 'Annotation';
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function addMotivation(Motivation|string $motivation): self
    {
        if (!in_array($motivation, $this->motivations, true)) {
            $this->motivations[] = $motivation;
        }

        return $this;
    }

    /**
     * @return list<Motivation|string>
     */
    public function getMotivations(): array
    {
        return $this->motivations;
    }

    public function hasMotivation(Motivation|string $motivation): bool
    {
        $value = $motivation instanceof Motivation ? $motivation->value : $motivation;
        foreach ($this->motivations as $m) {
            if (($m instanceof Motivation ? $m->value : $m) === $value) {
                return true;
            }
        }

        return false;
    }

    public function addBody(Body $body): self
    {
        $this->bodies[] = $body;

        return $this;
    }

    /**
     * Replaces all bodies; null removes them.
     */
    public function setBody(?Body $body): self
    {
        $this->bodies = $body === null ? [] : [$body];

        return $this;
    }

    /**
     * @return list<Body>
     */
    public function getBodies(): array
    {
        return $this->bodies;
    }

    /**
     * Replaces all targets. A string may include a media fragment, e.g. "…/canvas/1#xywh=0,0,100,100";
     * a Canvas is written as its id; use a SpecificResource for a shape, point or style, or a
     * Reference for a Canvas in another Manifest.
     */
    public function setTarget(Canvas|SpecificResource|Reference|string $target): self
    {
        $this->targets = [$target];

        return $this;
    }

    public function addTarget(Canvas|SpecificResource|Reference|string $target): self
    {
        $this->targets[] = $target;

        return $this;
    }

    /**
     * @return list<Canvas|SpecificResource|Reference|string>
     */
    public function getTargets(): array
    {
        return $this->targets;
    }

    /**
     * A CSS stylesheet for the styleClass of its SpecificResources (IIIF Cookbook recipe 0045). Null removes it.
     */
    public function setStylesheet(?string $url): self
    {
        $this->stylesheet = $url;
        $this->inlineStylesheet = false;

        return $this;
    }

    /**
     * CSS written into the annotation as a CssStylesheet (IIIF Cookbook recipe 0040). Null removes it.
     */
    public function setInlineStylesheet(?string $css): self
    {
        $this->stylesheet = $css;
        $this->inlineStylesheet = $css !== null;

        return $this;
    }

    /**
     * @return string|null the stylesheet URL, or the CSS if isStylesheetInline()
     */
    public function getStylesheet(): ?string
    {
        return $this->stylesheet;
    }

    public function isStylesheetInline(): bool
    {
        return $this->inlineStylesheet;
    }

    public function setTimeMode(?TimeMode $timeMode): self
    {
        $this->timeMode = $timeMode;

        return $this;
    }

    public function getTimeMode(): ?TimeMode
    {
        return $this->timeMode;
    }

    public function setCreator(CreatorAgent|string|null $creator): self
    {
        $this->creator = $creator;

        return $this;
    }

    public function getCreator(): CreatorAgent|string|null
    {
        return $this->creator;
    }

    public function setGenerator(?Software $generator): self
    {
        $this->generator = $generator;

        return $this;
    }

    public function getGenerator(): ?Software
    {
        return $this->generator;
    }

    public function setCreated(?\DateTimeInterface $created): self
    {
        $this->created = $created === null ? null : self::utc($created);

        return $this;
    }

    public function getCreated(): ?\DateTimeImmutable
    {
        return $this->created;
    }

    public function setModified(?\DateTimeInterface $modified): self
    {
        $this->modified = $modified === null ? null : self::utc($modified);

        return $this;
    }

    public function getModified(): ?\DateTimeImmutable
    {
        return $this->modified;
    }

    /**
     * Lifecycle/moderation status, written as `schema:creativeWorkStatus` (e.g. "Draft", "Rejected").
     * Null or an empty string removes it.
     */
    public function setStatus(?string $status): self
    {
        $this->status = $status === '' ? null : $status;

        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    private static function utc(\DateTimeInterface $dateTime): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($dateTime)->setTimezone(new \DateTimeZone('UTC'));
    }
}
