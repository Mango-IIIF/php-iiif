<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Service\Service;
use Pcw\Iiif\Presentation\Value\Behavior;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\RequiredStatement;
use Pcw\Iiif\Presentation\Value\Rights;

/**
 * Properties shared by every IIIF resource.
 *
 * Objects are mutable: every setter and add…() method changes the object and returns it,
 * so calls can be chained or written as separate statements. Setters accept null to unset.
 * Nothing is checked for completeness until you validate or serialise.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
abstract class Resource
{
    protected ?string $id = null;

    private ?LanguageMap $label = null;
    private ?LanguageMap $summary = null;
    /** @var list<MetadataEntry> */
    private array $metadata = [];
    private ?RequiredStatement $requiredStatement = null;
    private ?Rights $rights = null;
    /** @var list<Agent> */
    private array $providers = [];
    /** @var list<ContentResource> */
    private array $thumbnails = [];
    /** @var list<LinkedResource> */
    private array $homepages = [];
    /** @var list<LinkedResource> */
    private array $seeAlso = [];
    /** @var list<LinkedResource> */
    private array $renderings = [];
    /** @var list<Service> */
    private array $services = [];
    /** @var list<LinkedResource> */
    private array $partOf = [];
    /** @var list<Behavior> */
    private array $behaviors = [];
    /** @var list<AnnotationPage> */
    private array $annotations = [];
    /** @var array<string, mixed> */
    private array $extra = [];

    /**
     * The IIIF `type`, e.g. "Manifest".
     */
    abstract public function getType(): string;

    public function getId(): ?string
    {
        return $this->id;
    }

    public function setId(string $id): static
    {
        $this->id = $id;

        return $this;
    }

    /**
     * @param LanguageInput|null $label
     */
    public function setLabel(LanguageMap|string|array|null $label): static
    {
        $this->label = $label === null ? null : LanguageMap::coerce($label);

        return $this;
    }

    public function getLabel(): ?LanguageMap
    {
        return $this->label;
    }

    /**
     * @param LanguageInput|null $summary
     */
    public function setSummary(LanguageMap|string|array|null $summary): static
    {
        $this->summary = $summary === null ? null : LanguageMap::coerce($summary);

        return $this;
    }

    public function getSummary(): ?LanguageMap
    {
        return $this->summary;
    }

    public function addMetadata(MetadataEntry $entry): static
    {
        $this->metadata[] = $entry;

        return $this;
    }

    /**
     * @return list<MetadataEntry>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function clearMetadata(): static
    {
        $this->metadata = [];

        return $this;
    }

    public function setRequiredStatement(?RequiredStatement $statement): static
    {
        $this->requiredStatement = $statement;

        return $this;
    }

    public function getRequiredStatement(): ?RequiredStatement
    {
        return $this->requiredStatement;
    }

    /**
     * @param Rights|string|null $rights a string is checked with Rights::uri()
     */
    public function setRights(Rights|string|null $rights): static
    {
        $this->rights = is_string($rights) ? Rights::uri($rights) : $rights;

        return $this;
    }

    public function getRights(): ?Rights
    {
        return $this->rights;
    }

    public function addProvider(Agent $agent): static
    {
        $this->providers[] = $agent;

        return $this;
    }

    /**
     * @return list<Agent>
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    public function clearProviders(): static
    {
        $this->providers = [];

        return $this;
    }

    public function addThumbnail(ContentResource $thumbnail): static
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

    public function clearThumbnails(): static
    {
        $this->thumbnails = [];

        return $this;
    }

    /**
     * @param LanguageInput|null $label
     */
    public function addHomepage(
        string $url,
        LanguageMap|string|array|null $label = null,
        ?string $language = null,
        string $format = 'text/html',
    ): static {
        $this->homepages[] = LinkedResource::create($url, 'Text', $label, $format, $language);

        return $this;
    }

    /**
     * @return list<LinkedResource>
     */
    public function getHomepages(): array
    {
        return $this->homepages;
    }

    public function clearHomepages(): static
    {
        $this->homepages = [];

        return $this;
    }

    /**
     * @param LanguageInput|null $label
     * @param string|null $type defaults to "Text" for text/html and "Dataset" otherwise
     */
    public function addSeeAlso(
        string $url,
        ?string $format = null,
        ?string $profile = null,
        LanguageMap|string|array|null $label = null,
        ?string $type = null,
        ?string $language = null,
    ): static {
        $type ??= $format === 'text/html' ? 'Text' : 'Dataset';
        $this->seeAlso[] = LinkedResource::create($url, $type, $label, $format, $language, $profile);

        return $this;
    }

    /**
     * @return list<LinkedResource>
     */
    public function getSeeAlso(): array
    {
        return $this->seeAlso;
    }

    public function clearSeeAlso(): static
    {
        $this->seeAlso = [];

        return $this;
    }

    /**
     * An alternative representation, e.g. a PDF download or a transcript (IIIF Cookbook recipe 0017).
     * Add one per language for transcripts in several languages.
     *
     * @param LanguageInput $label
     * @param string|null $profile the schema it follows, e.g. "http://www.loc.gov/standards/alto/" for ALTO OCR (recipe 0068)
     */
    public function addRendering(
        string $url,
        LanguageMap|string|array $label,
        string $format,
        string $type = 'Text',
        ?string $language = null,
        ?string $profile = null,
    ): static {
        $this->renderings[] = LinkedResource::create($url, $type, $label, $format, $language, $profile);

        return $this;
    }

    /**
     * @return list<LinkedResource>
     */
    public function getRenderings(): array
    {
        return $this->renderings;
    }

    public function clearRenderings(): static
    {
        $this->renderings = [];

        return $this;
    }

    public function addService(Service $service): static
    {
        $this->services[] = $service;

        return $this;
    }

    /**
     * @return list<Service>
     */
    public function getServices(): array
    {
        return $this->services;
    }

    public function clearServices(): static
    {
        $this->services = [];

        return $this;
    }

    /**
     * @param LanguageInput|null $label
     */
    public function addPartOf(string $id, string $type, LanguageMap|string|array|null $label = null): static
    {
        $this->partOf[] = LinkedResource::create($id, $type, $label);

        return $this;
    }

    /**
     * @return list<LinkedResource>
     */
    public function getPartOf(): array
    {
        return $this->partOf;
    }

    public function clearPartOf(): static
    {
        $this->partOf = [];

        return $this;
    }

    public function addBehavior(Behavior $behavior): static
    {
        if (!in_array($behavior, $this->behaviors, true)) {
            $this->behaviors[] = $behavior;
        }

        return $this;
    }

    /**
     * @return list<Behavior>
     */
    public function getBehaviors(): array
    {
        return $this->behaviors;
    }

    public function clearBehaviors(): static
    {
        $this->behaviors = [];

        return $this;
    }

    /**
     * Attaches non-painting annotations. Whether the page is embedded or referenced is decided by
     * the page (AnnotationPage::embedded() / referenced()), or else when serialising
     * (SerializationOptions::$embedAnnotations).
     */
    public function addAnnotationPage(AnnotationPage $page): static
    {
        $this->annotations[] = $page;

        return $this;
    }

    /**
     * @return list<AnnotationPage>
     */
    public function getAnnotationPages(): array
    {
        return $this->annotations;
    }

    public function clearAnnotationPages(): static
    {
        $this->annotations = [];

        return $this;
    }

    /**
     * Escape hatch for properties and extensions the library doesn't model. Written out unchanged; null removes it.
     */
    public function setExtra(string $property, mixed $value): static
    {
        if ($value === null) {
            unset($this->extra[$property]);
        } else {
            $this->extra[$property] = $value;
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }
}
