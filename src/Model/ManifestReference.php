<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;

/**
 * A Collection member that isn't built in full here, e.g. a Manifest on another site.
 * It holds only what a Collection lists: id, type, label, thumbnail, navDate and navPlace.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class ManifestReference
{
    private ?LanguageMap $label = null;
    /** @var list<ContentResource> */
    private array $thumbnails = [];
    private ?NavDate $navDate = null;
    private ?NavPlace $navPlace = null;

    private function __construct(private readonly string $id, private readonly string $type)
    {
    }

    /**
     * @param LanguageInput|null $label
     * @param string $type "Manifest", or "Collection" for a sub-collection
     */
    public static function create(string $id, LanguageMap|string|array|null $label = null, string $type = 'Manifest'): self
    {
        if ($type !== 'Manifest' && $type !== 'Collection') {
            throw new InvalidArgumentException(sprintf('A Collection member is a Manifest or a Collection, "%s" given', $type));
        }

        return (new self($id, $type))->setLabel($label);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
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

    public function addThumbnail(ContentResource $thumbnail): self
    {
        $this->thumbnails[] = $thumbnail;

        return $this;
    }

    /**
     * @return list<ContentResource>
     */
    public function getThumbnails(): array
    {
        return $this->thumbnails;
    }

    public function setNavDate(?NavDate $navDate): self
    {
        $this->navDate = $navDate;

        return $this;
    }

    public function getNavDate(): ?NavDate
    {
        return $this->navDate;
    }

    public function setNavPlace(?NavPlace $navPlace): self
    {
        $this->navPlace = $navPlace;

        return $this;
    }

    public function getNavPlace(): ?NavPlace
    {
        return $this->navPlace;
    }
}
