<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Body;

use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Software;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\Measure;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * Text written into the annotation itself: a comment, a tag, a transcription (IIIF Cookbook
 * recipes 0021, 0266 and 0346).
 */
final class TextualBody implements Body
{
    private ?string $id = null;
    private Motivation|string|null $purpose = null;
    private ?Software $generator = null;

    private function __construct(private string $value, private ?string $language, private ?string $format)
    {
    }

    /**
     * @param string|null $language a BCP 47 code, e.g. "en"
     * @param string|null $format null leaves `format` out
     */
    public static function create(string $value, ?string $language = null, ?string $format = 'text/plain'): self
    {
        return (new self($value, null, null))->setLanguage($language)->setFormat($format);
    }

    /**
     * One body per language with a non-empty value, e.g. ['en' => 'A cat', 'cy' => 'Cath'].
     * Add them all to the annotation, or to a Choice so viewers show one language.
     *
     * @param array<string, string|null> $values keyed by language
     *
     * @return list<self>
     */
    public static function multilingual(array $values, string $format = 'text/plain'): array
    {
        $bodies = [];
        foreach ($values as $language => $value) {
            if ($value !== null && $value !== '') {
                $bodies[] = self::create($value, (string) $language, $format);
            }
        }

        return $bodies;
    }

    public function getType(): string
    {
        return 'TextualBody';
    }

    /**
     * Optional; a TextualBody is usually only embedded in its annotation.
     */
    public function setId(?string $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function setValue(string $value): self
    {
        $this->value = $value;

        return $this;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setLanguage(?string $language): self
    {
        if ($language !== null) {
            LanguageMap::assertLanguage($language);
        }
        $this->language = $language;

        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setFormat(?string $format): self
    {
        $this->format = $format === null ? null : Measure::mediaType('TextualBody', $format);

        return $this;
    }

    public function getFormat(): ?string
    {
        return $this->format;
    }

    /**
     * Why this body is there, e.g. Motivation::Tagging for a tag among several bodies.
     */
    public function setPurpose(Motivation|string|null $purpose): self
    {
        if ($purpose === '') {
            throw new InvalidArgumentException('TextualBody purpose must not be empty');
        }
        $this->purpose = $purpose;

        return $this;
    }

    public function getPurpose(): Motivation|string|null
    {
        return $this->purpose;
    }

    /**
     * The software that wrote the text, e.g. the AI model behind a suggested transcription. Null
     * means a person wrote it.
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
