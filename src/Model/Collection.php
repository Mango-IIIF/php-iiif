<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Model\Service\Service;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * An ordered list of Manifests and Collections, e.g. the volumes of a work or the issues of a
 * newspaper (IIIF Cookbook recipes 0030, 0032 and 0068). Members are always written in reduced
 * form: id, type, label, thumbnail, navDate and navPlace.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class Collection extends Resource
{
    use NavigationProperties;
    use ViewingDirectionProperty;

    /** @var list<Manifest|Collection|ManifestReference> */
    private array $items = [];
    /** @var list<Service> */
    private array $topLevelServices = [];

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /**
     * @param LanguageInput|null $label required, but only checked when you validate or serialise
     */
    public static function create(string $id, LanguageMap|string|array|null $label = null): self
    {
        return (new self($id))->setLabel($label);
    }

    public function getType(): string
    {
        return 'Collection';
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    /**
     * A Manifest or Collection built here, or a ManifestReference to one that isn't (e.g. on another site).
     */
    public function addItem(Manifest|Collection|ManifestReference $item): self
    {
        $this->items[] = $item;

        return $this;
    }

    /**
     * @return list<Manifest|Collection|ManifestReference>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * A service description shared by resources in the collection (`services`).
     */
    public function addTopLevelService(Service $service): self
    {
        $this->topLevelServices[] = $service;

        return $this;
    }

    /**
     * @return list<Service>
     */
    public function getTopLevelServices(): array
    {
        return $this->topLevelServices;
    }
}
