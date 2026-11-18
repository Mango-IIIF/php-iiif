<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * A `provider`: the organisation or person that makes a resource available.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class Agent
{
    /** @var list<LinkedResource> */
    private array $homepages = [];
    /** @var list<ContentResource> */
    private array $logos = [];
    /** @var list<LinkedResource> */
    private array $seeAlso = [];

    private function __construct(
        private readonly string $id,
        private readonly LanguageMap $label,
    ) {
    }

    /**
     * @param LanguageInput $label
     */
    public static function create(string $id, LanguageMap|string|array $label): self
    {
        return new self($id, LanguageMap::coerce($label));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getLabel(): LanguageMap
    {
        return $this->label;
    }

    /**
     * @param LanguageInput|null $label
     */
    public function addHomepage(
        string $url,
        LanguageMap|string|array|null $label = null,
        ?string $language = null,
        string $format = 'text/html',
    ): self {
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

    public function addLogo(ContentResource $logo): self
    {
        $this->logos[] = $logo;

        return $this;
    }

    /**
     * @return list<ContentResource>
     */
    public function getLogos(): array
    {
        return $this->logos;
    }

    /**
     * @param LanguageInput|null $label
     */
    public function addSeeAlso(
        string $url,
        ?string $format = null,
        ?string $profile = null,
        LanguageMap|string|array|null $label = null,
    ): self {
        $type = $format === 'text/html' ? 'Text' : 'Dataset';
        $this->seeAlso[] = LinkedResource::create($url, $type, $label, $format, null, $profile);

        return $this;
    }

    /**
     * @return list<LinkedResource>
     */
    public function getSeeAlso(): array
    {
        return $this->seeAlso;
    }
}
