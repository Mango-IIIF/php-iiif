<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Model\Resource;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * Anything that can be painted on a Canvas, used as a thumbnail, or used as an annotation body.
 *
 * Each subclass's create() requires the properties that type needs, as non-nullable
 * parameters, so a missing value is flagged by your IDE and PHPStan.
 */
abstract class ContentResource extends Resource implements Body
{
    private ?string $format = null;
    /** @var list<string> */
    private array $languages = [];
    private ?string $profile = null;

    protected function __construct(string $id, ?string $format)
    {
        $this->id = $id;
        $this->setFormat($format);
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    /**
     * Null if the format was left out (Image::withoutDimensions() or setFormat(null)).
     */
    public function getFormat(): ?string
    {
        return $this->format;
    }

    /**
     * The media type, e.g. "image/jpeg". The spec recommends one; null leaves it out.
     */
    public function setFormat(?string $format): static
    {
        $this->format = $format === null ? null : Measure::mediaType($this->getType(), $format);

        return $this;
    }

    public function addLanguage(string $language): static
    {
        LanguageMap::assertLanguage($language);
        if (!in_array($language, $this->languages, true)) {
            $this->languages[] = $language;
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getLanguages(): array
    {
        return $this->languages;
    }

    public function setProfile(?string $profile): static
    {
        $this->profile = $profile;

        return $this;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }
}
