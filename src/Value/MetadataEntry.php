<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

/**
 * One label/value pair in a resource's `metadata`.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class MetadataEntry
{
    private function __construct(
        private readonly LanguageMap $label,
        private readonly LanguageMap $value,
    ) {
    }

    /**
     * @param LanguageInput $label
     * @param LanguageInput $value
     */
    public static function create(LanguageMap|string|array $label, LanguageMap|string|array $value): self
    {
        return new self(LanguageMap::coerce($label), LanguageMap::coerce($value));
    }

    public function getLabel(): LanguageMap
    {
        return $this->label;
    }

    public function getValue(): LanguageMap
    {
        return $this->value;
    }
}
