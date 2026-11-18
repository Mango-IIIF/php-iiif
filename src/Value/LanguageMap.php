<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A IIIF language map: {"en": ["…"], "cy": ["…"], "none": ["…"]}.
 *
 * Immutable. Null and blank values are dropped, so a map built from optional
 * fields only contains the languages that actually have a value.
 *
 * @phpstan-type LanguageInput LanguageMap|string|array<array-key, string|list<string|null>|null>
 */
final class LanguageMap implements \Countable
{
    public const NONE = 'none';

    /** Primary language subtag (2–3 letters) plus optional subtags: "en", "cy", "en-GB", "zh-Hant". */
    private const LANGUAGE_PATTERN = '/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{1,8})*$/';

    /**
     * @param array<string, non-empty-list<string>> $values
     */
    private function __construct(private readonly array $values)
    {
    }

    /**
     * @param array<array-key, string|list<string|null>|null> $values language => value or values
     */
    public static function from(array $values): self
    {
        $clean = [];
        foreach ($values as $language => $value) {
            $language = (string) $language;
            self::assertLanguage($language);
            $list = self::clean($value);
            if ($list !== []) {
                $clean[$language] = [...($clean[$language] ?? []), ...$list];
            }
        }

        return new self($clean);
    }

    /**
     * Language-neutral values such as names, references and dates.
     *
     * @param string|list<string|null> ...$values
     */
    public static function none(string|array ...$values): self
    {
        $flat = [];
        foreach ($values as $value) {
            foreach ((array) $value as $item) {
                $flat[] = $item;
            }
        }

        return self::from([self::NONE => $flat]);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Accepts the shorthand forms used throughout the API: a LanguageMap,
     * a plain string (language-neutral) or a language => value array.
     *
     * @param LanguageInput $value
     */
    public static function coerce(self|string|array $value): self
    {
        return match (true) {
            $value instanceof self => $value,
            is_string($value) => self::none($value),
            default => self::from($value),
        };
    }

    public static function isValidLanguage(string $language): bool
    {
        return $language === self::NONE || preg_match(self::LANGUAGE_PATTERN, $language) === 1;
    }

    public static function assertLanguage(string $language): void
    {
        if (!self::isValidLanguage($language)) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not a valid BCP 47 language code (e.g. "en", "cy", "en-GB") or "none"',
                $language,
            ));
        }
    }

    /**
     * Returns a copy with the values for one language replaced (removed if empty).
     *
     * @param string|list<string|null>|null $values
     */
    public function with(string $language, string|array|null $values): self
    {
        self::assertLanguage($language);
        $copy = $this->values;
        $list = self::clean($values);
        if ($list === []) {
            unset($copy[$language]);
        } else {
            $copy[$language] = $list;
        }

        return new self($copy);
    }

    /**
     * Returns a copy with the other map's values appended, language by language.
     */
    public function merge(self $other): self
    {
        $copy = $this->values;
        foreach ($other->values as $language => $list) {
            $copy[$language] = [...($copy[$language] ?? []), ...$list];
        }

        return new self($copy);
    }

    /**
     * @return list<string>
     */
    public function get(string $language): array
    {
        return $this->values[$language] ?? [];
    }

    public function has(string $language): bool
    {
        return isset($this->values[$language]);
    }

    /**
     * The first value in the first preferred language that has one, otherwise the first value of any language.
     */
    public function first(string ...$preferred): ?string
    {
        foreach ($preferred as $language) {
            if (isset($this->values[$language])) {
                return $this->values[$language][0];
            }
        }
        foreach ($this->values as $list) {
            return $list[0];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function languages(): array
    {
        return array_keys($this->values);
    }

    public function isEmpty(): bool
    {
        return $this->values === [];
    }

    public function count(): int
    {
        return count($this->values);
    }

    /**
     * Applies $fn(value, language) to every value. Values that become blank are dropped.
     *
     * @param callable(string, string): string $fn
     */
    public function map(callable $fn): self
    {
        $mapped = [];
        foreach ($this->values as $language => $list) {
            $mapped[$language] = array_map(static fn (string $value): string => $fn($value, $language), $list);
        }

        return self::from($mapped);
    }

    /**
     * @return array<string, non-empty-list<string>>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * @return list<string>
     */
    private static function clean(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        $clean = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if ($item === null) {
                continue;
            }
            if (!is_string($item)) {
                throw new InvalidArgumentException(sprintf('Language map values must be strings, %s given', get_debug_type($item)));
            }
            if (trim($item) !== '') {
                $clean[] = $item;
            }
        }

        return $clean;
    }
}
