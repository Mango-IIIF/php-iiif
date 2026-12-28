<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * @phpstan-import-type LanguageSpec from MappingConfig
 */
final class LanguageFields
{
    /**
     * @param array<string, mixed> $entity
     * @param LanguageSpec $spec
     * @param (callable(string): string)|null $transform
     */
    public static function read(array $entity, string|array|\Closure $spec, ?string $defaultLanguage = null, ?callable $transform = null): LanguageMap
    {
        if ($spec instanceof \Closure) {
            $raw = $spec($entity);
            if ($raw instanceof LanguageMap) {
                $values = $raw;
            } elseif (is_array($raw) && self::isLanguageMap($raw)) {
                /** @var array<string, list<string|null>|string|null> $mapInput */
                $mapInput = [];
                foreach ($raw as $lang => $entry) {
                    if (is_string($entry) || $entry === null) {
                        $mapInput[(string) $lang] = $entry;
                    } elseif (is_array($entry)) {
                        $mapInput[(string) $lang] = array_values(array_map(
                            static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null,
                            $entry,
                        ));
                    }
                }
                $values = LanguageMap::from($mapInput);
            } else {
                $values = LanguageMap::from([$defaultLanguage ?? LanguageMap::NONE => array_map(strval(...), FieldReader::values(['text' => $raw], 'text'))]);
            }
        } else {
            $fields = is_array($spec) ? $spec : [$defaultLanguage ?? LanguageMap::NONE => $spec];
            $values = [];
            foreach ($fields as $language => $field) {
                if ($field instanceof \Closure) {
                    $values[$language] = self::read($entity, $field, $language)->get($language);
                } else {
                    $values[$language] = array_map(strval(...), FieldReader::values($entity, $field));
                }
            }
            $values = LanguageMap::from($values);
        }

        return $transform === null ? $values : $values->map($transform);
    }

    /**
     * @param array<string, array<string, mixed>> $translations
     * @param (callable(string): string)|null $transform
     */
    public static function fromTranslations(array $translations, string $field, ?callable $transform = null): LanguageMap
    {
        $values = [];
        foreach ($translations as $language => $entity) {
            $values[$language] = array_map(strval(...), FieldReader::values($entity, $field));
        }
        $map = LanguageMap::from($values);

        return $transform === null ? $map : $map->map($transform);
    }

    /** @param array<mixed> $values */
    private static function isLanguageMap(array $values): bool
    {
        foreach (array_keys($values) as $key) {
            if (!is_string($key) || !LanguageMap::isValidLanguage($key)) {
                return false;
            }
        }

        return $values !== [];
    }
}
