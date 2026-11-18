<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * A reference to an external web resource, as used by homepage, seeAlso, rendering and partOf.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class LinkedResource
{
    /**
     * @param list<string> $languages
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly ?LanguageMap $label,
        public readonly ?string $format,
        public readonly array $languages,
        public readonly ?string $profile,
    ) {
    }

    /**
     * @param LanguageInput|null $label
     */
    public static function create(
        string $id,
        string $type,
        LanguageMap|string|array|null $label = null,
        ?string $format = null,
        ?string $language = null,
        ?string $profile = null,
    ): self {
        if ($language !== null) {
            LanguageMap::assertLanguage($language);
        }

        return new self(
            $id,
            $type,
            $label === null ? null : LanguageMap::coerce($label),
            $format,
            $language === null ? [] : [$language],
            $profile,
        );
    }
}
