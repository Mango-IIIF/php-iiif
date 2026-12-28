<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

/**
 * Reads values out of a Drupal-normalised entity array (`$entity->toArray()`), where every field is
 * a list of items such as [['value' => 'A cat']], [['target_id' => 42]] or [['uri' => …, 'title' => …]].
 * Plain values (`'title' => 'A cat'`) are accepted too, for hand-written arrays.
 *
 * A field spec is a field name, a field name and one property of its items ("field.property"), or a
 * Closure that is given the whole entity. The property form reads one column of a field: a
 * reference ("field_canvas_key.target_id"), or one part of a compound field whose items hold several
 * values ("field_resource.uri", "field_resource.title_cy"). Drupal field names never contain a dot.
 *
 * @phpstan-type FieldSpec string|\Closure(array<string, mixed>): mixed
 */
final class FieldReader
{
    /** The item properties tried, in order, when none are given. */
    private const DEFAULT_PROPERTIES = ['value', 'target_id', 'uri'];

    /**
     * Every non-empty value of the field.
     *
     * @param array<string, mixed> $entity
     * @param FieldSpec $spec
     *
     * @return list<string|int|float|bool>
     */
    public static function values(array $entity, string|\Closure $spec, string ...$properties): array
    {
        return array_values(array_filter(
            self::aligned($entity, $spec, ...$properties),
            static fn (string|int|float|bool|null $v): bool => $v !== null,
        ));
    }

    /**
     * Every value of the field, keeping empty ones as null, so the list lines up with another
     * multi-value field (e.g. one generator per resource).
     *
     * @param array<string, mixed> $entity
     * @param FieldSpec $spec
     *
     * @return list<string|int|float|bool|null>
     */
    public static function aligned(array $entity, string|\Closure $spec, string ...$properties): array
    {
        $properties = $properties === [] ? self::DEFAULT_PROPERTIES : array_values($properties);
        $out = [];
        foreach (self::items($entity, $spec) as $item) {
            $value = is_array($item) ? self::pick($item, $properties) : $item;
            $out[] = is_scalar($value) && $value !== '' ? $value : null;
        }

        return $out;
    }

    /**
     * The first non-empty value as a string, or null.
     *
     * @param array<string, mixed> $entity
     * @param FieldSpec $spec
     */
    public static function string(array $entity, string|\Closure $spec, string ...$properties): ?string
    {
        $values = self::values($entity, $spec, ...$properties);

        return $values === [] ? null : (string) $values[0];
    }

    /**
     * Link field items as uri and title, e.g. [['uri' => 'https://…', 'title' => 'Ammanford']].
     * A plain string is a uri with no title; items without a uri are skipped.
     *
     * @param array<string, mixed> $entity
     * @param FieldSpec $spec
     *
     * @return list<array{uri: string, title: string|null}>
     */
    public static function links(array $entity, string|\Closure $spec): array
    {
        $links = [];
        foreach (self::items($entity, $spec) as $item) {
            $uri = is_array($item) ? ($item['uri'] ?? $item['value'] ?? null) : $item;
            if (!is_string($uri) || $uri === '') {
                continue;
            }
            $title = is_array($item) && isset($item['title']) && is_scalar($item['title']) && $item['title'] !== '' ? (string) $item['title'] : null;
            $links[] = ['uri' => $uri, 'title' => $title];
        }

        return $links;
    }

    /**
     * The name used for a spec in messages: the field name, or "(callable)".
     *
     * @param FieldSpec $spec
     */
    public static function name(string|\Closure $spec): string
    {
        return is_string($spec) ? $spec : '(callable)';
    }

    /**
     * Normalized reference items, including shorthand scalar IDs used in hand-written arrays.
     *
     * @param array<string, mixed> $entity
     * @param FieldSpec $spec
     *
     * @return array<int, array<string, mixed>>
     */
    public static function references(array $entity, string|\Closure $spec): array
    {
        $references = [];
        foreach (self::items($entity, $spec) as $index => $item) {
            if (is_array($item) && $item !== []) {
                /** @var array<string, mixed> $normalized */
                $normalized = [];
                foreach ($item as $key => $value) {
                    $normalized[(string) $key] = $value;
                }
                $references[$index] = $normalized;
            } elseif (is_int($item) || (is_string($item) && trim($item) !== '')) {
                $references[$index] = ['target_id' => $item];
            }
        }

        return $references;
    }

    /**
     * The field and property of a "field.property" spec, or null for a plain field name or Closure.
     *
     * @param FieldSpec|null $spec
     *
     * @return array{0: string, 1: string}|null
     */
    public static function property(string|\Closure|null $spec): ?array
    {
        if (!is_string($spec) || !str_contains($spec, '.')) {
            return null;
        }
        [$field, $property] = explode('.', $spec, 2);

        return $field !== '' && $property !== '' ? [$field, $property] : null;
    }

    /**
     * @param array<string, mixed> $entity
     * @param FieldSpec $spec
     *
     * @return list<mixed>
     */
    private static function items(array $entity, string|\Closure $spec): array
    {
        // A hand-written array may use a dotted key itself; that wins.
        $property = is_string($spec) && !array_key_exists($spec, $entity) ? self::property($spec) : null;
        if ($property !== null) {
            // One column of the field: each item's property, null where an item doesn't have it.
            return array_map(
                static fn (mixed $item): mixed => is_array($item) ? ($item[$property[1]] ?? null) : null,
                self::items($entity, $property[0]),
            );
        }
        $raw = $spec instanceof \Closure ? $spec($entity) : ($entity[$spec] ?? null);

        return match (true) {
            $raw === null => [],
            is_array($raw) && array_is_list($raw) => $raw,
            default => [$raw],
        };
    }

    /**
     * @param array<mixed> $item
     * @param list<string> $properties
     */
    private static function pick(array $item, array $properties): mixed
    {
        foreach ($properties as $property) {
            if (isset($item[$property])) {
                return $item[$property];
            }
        }

        return null;
    }
}
