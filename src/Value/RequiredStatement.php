<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

/**
 * The single `requiredStatement` a resource may have (typically attribution and licence).
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class RequiredStatement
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

    /**
     * Returns a copy with more text added to the value, e.g. a licence statement after the attribution.
     *
     * Languages present in both are joined with $separator. Language-neutral ("none") text is
     * appended to every language of the existing value.
     *
     * @param LanguageInput $more
     */
    public function appendValue(LanguageMap|string|array $more, string $separator = ' '): self
    {
        $more = LanguageMap::coerce($more);
        $value = $this->value;
        $languages = array_values(array_diff($value->languages(), [LanguageMap::NONE]));

        foreach ($more->languages() as $language) {
            if ($language === LanguageMap::NONE && $languages !== []) {
                continue;
            }
            $value = $value->with($language, self::join($value->get($language), $more->get($language), $separator));
        }

        $neutral = $more->get(LanguageMap::NONE);
        if ($neutral !== [] && $languages !== []) {
            foreach ($languages as $language) {
                $value = $value->with($language, self::join($value->get($language), $neutral, $separator));
            }
        }

        return new self($this->label, $value);
    }

    /**
     * @param list<string> $existing
     * @param list<string> $more
     *
     * @return list<string>
     */
    private static function join(array $existing, array $more, string $separator): array
    {
        if ($existing === []) {
            return $more;
        }
        if ($more === []) {
            return $existing;
        }

        return [implode($separator, [...$existing, ...$more])];
    }
}
