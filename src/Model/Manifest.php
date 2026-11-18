<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Model\Service\AutoCompleteService2;
use Pcw\Iiif\Presentation\Model\Service\SearchService2;
use Pcw\Iiif\Presentation\Model\Service\Service;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class Manifest extends Resource
{
    use NavigationProperties;
    use ViewingDirectionProperty;

    /** @var list<Canvas> */
    private array $items = [];
    private string|SpecificResource|null $start = null;
    /** @var list<Service> */
    private array $topLevelServices = [];
    /** @var list<Range> */
    private array $structures = [];
    /** @var array<string, IdSequence> keyed by base, so several tables of contents don't reuse ids */
    private array $rangeIds = [];

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /**
     * Only the id is needed up front. The label is required, but it's only checked
     * when you validate or serialise, so it can be set later.
     *
     * @param LanguageInput|null $label
     */
    public static function create(string $id, LanguageMap|string|array|null $label = null): self
    {
        return (new self($id))->setLabel($label);
    }

    public function getType(): string
    {
        return 'Manifest';
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function addItem(Canvas $canvas): self
    {
        $this->items[] = $canvas;

        return $this;
    }

    /**
     * @return list<Canvas>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    public function canvas(string $id): ?Canvas
    {
        foreach ($this->items as $canvas) {
            if ($canvas->getId() === $id) {
                return $canvas;
            }
        }

        return null;
    }

    public function removeItem(string $canvasId): self
    {
        $this->items = array_values(array_filter(
            $this->items,
            static fn (Canvas $canvas): bool => $canvas->getId() !== $canvasId,
        ));

        return $this;
    }

    /**
     * A top-level Range (`structures`), e.g. a table of contents.
     */
    public function addStructure(Range $range): self
    {
        $this->structures[] = $range;

        return $this;
    }

    /**
     * @return list<Range>
     */
    public function getStructures(): array
    {
        return $this->structures;
    }

    public function clearStructures(): self
    {
        $this->structures = [];

        return $this;
    }

    /**
     * Starts a table of contents and returns its top Range, numbered "{base}/1". Each
     * addChapter() on it or its chapters takes the next number ("{base}/2", …), in the order
     * they are added (IIIF Cookbook recipe 0026).
     *
     * @param LanguageInput $label
     * @param string|null $base defaults to "{manifest}/range"
     */
    public function addTableOfContents(LanguageMap|string|array $label, ?string $base = null): Range
    {
        $base ??= $this->getId() . '/range';
        $toc = Range::numbered($this->rangeIds[$base] ??= IdSequence::create($base), $label);
        $this->addStructure($toc);

        return $toc;
    }

    /**
     * Finds a Range by id at any depth in `structures`.
     */
    public function range(string $id): ?Range
    {
        $pending = $this->structures;
        while (($range = array_shift($pending)) !== null) {
            if ($range->getId() === $id) {
                return $range;
            }
            array_push($pending, ...$range->getRanges());
        }

        return null;
    }

    /**
     * The Canvas a client should show first, or a SpecificResource for a point within one,
     * e.g. a PointSelector::t() to start playback part way through (IIIF Cookbook recipe 0015).
     */
    public function setStart(Canvas|SpecificResource|string|null $start): self
    {
        $this->start = $start instanceof Canvas ? $start->getId() : $start;

        return $this;
    }

    /**
     * @return string|SpecificResource|null the start Canvas id, or the SpecificResource
     */
    public function getStart(): string|SpecificResource|null
    {
        return $this->start;
    }

    /**
     * A service description shared by resources in the manifest (`services`).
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

    /**
     * Advertises where this manifest's annotations can be searched (IIIF Content Search 2.0), with
     * query suggestions if an autocomplete URL is given. Replaces any search service already set;
     * null removes it.
     */
    public function setSearchService(?string $url, ?string $autocompleteUrl = null): self
    {
        $others = array_filter($this->getServices(), static fn (Service $s): bool => !$s instanceof SearchService2);
        $this->clearServices();
        foreach ($others as $service) {
            $this->addService($service);
        }
        if ($url !== null) {
            $search = SearchService2::create($url);
            if ($autocompleteUrl !== null) {
                $search->addService(AutoCompleteService2::create($autocompleteUrl));
            }
            $this->addService($search);
        }

        return $this;
    }

    public function getSearchService(): ?SearchService2
    {
        foreach ($this->getServices() as $service) {
            if ($service instanceof SearchService2) {
                return $service;
            }
        }

        return null;
    }
}
