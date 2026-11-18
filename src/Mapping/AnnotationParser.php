<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * The reverse of AnnotationMapper: turns a W3C / IIIF annotation (e.g. one an annotation editor
 * sends to be saved) into entity field values, using the same AnnotationMappingConfig. No HTTP and
 * no storage: the caller saves the fields.
 *
 * Only fields given by name can be written; Closure specs (and the key, creator and dates, which
 * the site sets itself) are skipped. Every configured field is returned, empty ones as [], so
 * saving the result replaces what was there.
 *
 * Anything that has no field to go in is an error, never dropped: several motivations or targets,
 * text in a language without a field, an unknown body or selector type.
 *
 * @phpstan-import-type FieldSpec from FieldReader
 * @phpstan-type FieldValues array<string, list<array<string, string|int>>>
 */
final class AnnotationParser
{
    /** @var list<Violation> */
    private array $problems = [];

    public function __construct(
        private readonly IdStrategy $ids,
        private readonly AnnotationMappingConfig $config,
    ) {
    }

    /**
     * @param array<string, mixed>|string $annotation the annotation as JSON or decoded JSON
     * @param string|int|null $item the item being annotated, if the target doesn't say (an external canvas)
     *
     * @return FieldValues
     *
     * @throws InvalidResourceException listing everything that cannot be stored
     */
    public function parse(array|string $annotation, string|int|null $item = null): array
    {
        $this->problems = [];
        if (is_string($annotation)) {
            try {
                $annotation = json_decode($annotation, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new InvalidResourceException([Violation::error('', 'Invalid JSON: ' . $e->getMessage(), 'parse-json')]);
            }
        }
        if (!is_array($annotation) || ($annotation['type'] ?? null) !== 'Annotation') {
            throw new InvalidResourceException([Violation::error('type', 'Not an Annotation', 'parse-type')]);
        }
        /** @var array<string, mixed> $annotation */
        $fields = [];
        $this->blank($fields);
        // id, creator and the dates are the site's to set, so they are accepted and replaced.
        $this->unknown($annotation, ['@context', 'id', 'type', 'motivation', 'label', 'body', 'target', 'creator', 'created', 'modified'], '');

        $motivations = self::list($annotation['motivation'] ?? null);
        $motivation = null;
        if (count($motivations) !== 1 || !is_string($motivations[0])) {
            $this->problems[] = Violation::error('motivation', sprintf('An annotation must have exactly one motivation, %d given', count($motivations)), 'parse-motivation');
        } else {
            $motivation = $motivations[0];
            $this->set($fields, $this->config->getMotivation(), [['value' => $motivation]], 'motivation');
        }

        $this->target($fields, $annotation['target'] ?? null, $item === null ? null : (string) $item);
        $this->label($fields, $annotation['label'] ?? null);
        $this->bodies($fields, self::list($annotation['body'] ?? null), $motivation);

        $this->fail();

        return $fields;
    }

    /**
     * Every configured named field, empty.
     *
     * @param FieldValues $fields
     */
    private function blank(array &$fields): void
    {
        $config = $this->config;
        $specs = [
            $config->getItem(), $config->getMotivation(), $config->getTargetCanvas(), $config->getTargetUri(),
            $config->getTargetManifest(), $config->getSelectorType(), $config->getSelectorValue(),
            ...array_values($config->getLabel()), ...array_values($config->getBody()), ...array_values($config->getGenerator()),
            $config->getResources(), $config->getResourceGenerator(), $config->getResourceManifest(), ...array_values($config->getResourceLabel()),
            $config->isFormatField() ? $config->getFormat() : null,
        ];
        foreach ($specs as $spec) {
            if (is_string($spec)) {
                $fields[FieldReader::property($spec)[0] ?? $spec] = [];
            }
        }
    }

    /**
     * @param FieldValues $fields
     */
    private function target(array &$fields, mixed $target, ?string $item): void
    {
        $targets = self::list($target);
        if (count($targets) !== 1) {
            $this->problems[] = Violation::error('target', sprintf('An annotation must have exactly one target, %d given', count($targets)), 'parse-target');

            return;
        }
        $target = $targets[0];
        $selector = null;
        $partOf = null;
        $sourceType = null;

        if (is_string($target)) {
            [$source, $fragment] = array_pad(explode('#', $target, 2), 2, null);
            $selector = $fragment === null || $fragment === '' ? null : ['fragment', $fragment];
        } elseif (is_array($target) && ($target['type'] ?? null) === 'SpecificResource') {
            $this->unknown($target, ['id', 'type', 'source', 'selector'], 'target');
            if (is_array($target['source'] ?? null)) {
                $this->unknown($target['source'], ['id', 'type', 'partOf'], 'target.source');
            }
            [$source, $sourceType, $partOf] = self::reference($target['source'] ?? null);
            $selectors = self::list($target['selector'] ?? null);
            if (count($selectors) > 1) {
                $this->problems[] = Violation::error('target.selector', 'Only one selector can be stored', 'parse-selector');
            } elseif ($selectors !== []) {
                $selector = $this->selector($selectors[0]);
            }
        } else {
            if (is_array($target)) {
                $this->unknown($target, ['id', 'type', 'partOf'], 'target');
            }
            [$source, $sourceType, $partOf] = self::reference($target);
        }
        if ($source === null || $source === '') {
            $this->problems[] = Violation::error('target', 'The target has no id', 'parse-target');

            return;
        }

        $manifestItem = $this->ids->parseManifest($source);
        $canvas = $this->ids->parseCanvas($source);
        if ($manifestItem !== null || $sourceType === 'Manifest') {
            if ($selector !== null) {
                $this->problems[] = Violation::error('target.selector', 'A selector needs a canvas to select from', 'parse-selector');
            }
            $item = $manifestItem === null ? $item : $this->sameItem($item, $manifestItem);
        } elseif ($canvas !== null) {
            $item = $this->sameItem($item, $canvas['item']);
            $this->set($fields, $this->config->getTargetCanvas(), [['value' => $canvas['key']]], 'target');
        } else {
            $this->set($fields, $this->config->getTargetUri(), [['value' => $source]], 'target');
            if ($partOf !== null && is_string($this->config->getTargetManifest())) {
                $this->set($fields, $this->config->getTargetManifest(), [['value' => $partOf]], 'target.source.partOf');
            }
        }
        if ($item === null) {
            $this->problems[] = Violation::error('target', sprintf('Cannot tell which item "%s" belongs to', $source), 'parse-item');
        } else {
            $this->set($fields, $this->config->getItem(), [['target_id' => preg_match('/^\d+$/', $item) === 1 ? (int) $item : $item]], 'target');
        }
        if ($selector !== null) {
            // With no type field, the type is worked out from the value when it is read back.
            if ($this->config->getSelectorType() !== null) {
                $this->set($fields, $this->config->getSelectorType(), [['value' => $selector[0]]], 'target.selector');
            }
            $this->set($fields, $this->config->getSelectorValue(), [['value' => $selector[1]]], 'target.selector');
        }
    }

    /**
     * @param FieldValues $fields
     */
    private function label(array &$fields, mixed $label): void
    {
        if ($label === null) {
            return;
        }
        if (is_string($label)) {
            $label = [LanguageMap::NONE => [$label]];
        }
        if (!is_array($label)) {
            $this->problems[] = Violation::error('label', 'The label must be a language map', 'parse-label');

            return;
        }
        foreach ($label as $language => $values) {
            $values = array_values(array_filter(self::list($values), static fn (mixed $v): bool => is_string($v) && $v !== ''));
            if ($values === []) {
                continue;
            }
            $spec = $this->config->getLabel()[(string) $language] ?? null;
            if ($spec === null) {
                $this->problems[] = Violation::error('label.' . $language, sprintf('There is no field for a label in "%s"', $language), 'parse-language');
                continue;
            }
            $this->set($fields, $spec, array_map(static fn (string $v): array => ['value' => $v], $values), 'label.' . $language);
        }
    }

    /**
     * @param FieldValues $fields
     * @param list<mixed> $bodies
     */
    private function bodies(array &$fields, array $bodies, ?string $motivation): void
    {
        /** @var array<string, string|null> $generators language => the generator of its first body */
        $generators = [];
        $resourceGenerators = [];
        $resourceManifests = [];
        $formatGiven = false;
        /** @var list<array<string, string>> $resourceNames language => name, per resource */
        $resourceNames = [];
        // A Choice of texts in different languages (IIIF Cookbook recipe 0346) is stored like
        // one text body per language.
        $expanded = [];
        foreach ($bodies as $i => $body) {
            if (is_array($body) && ($body['type'] ?? null) === 'Choice') {
                $this->unknown($body, ['type', 'items'], sprintf('body[%d]', $i));
                foreach (self::list($body['items'] ?? null) as $j => $item) {
                    if (!is_array($item) || ($item['type'] ?? null) !== 'TextualBody') {
                        $this->problems[] = Violation::error(sprintf('body[%d].items[%d]', $i, $j), 'A Choice can only be stored when it offers the same text in different languages', 'parse-choice');
                        continue;
                    }
                    $expanded[sprintf('body[%d].items[%d]', $i, $j)] = $item;
                }
                continue;
            }
            $expanded[sprintf('body[%d]', $i)] = $body;
        }

        foreach ($expanded as $path => $body) {
            $type = is_array($body) ? ($body['type'] ?? null) : null;
            if (!is_array($body) || !in_array($type, ['TextualBody', 'SpecificResource'], true)) {
                $this->problems[] = Violation::error($path, sprintf('A body of type %s cannot be stored; use TextualBody or SpecificResource', is_string($type) ? $type : 'untyped'), 'parse-body');
                continue;
            }
            $generator = self::generator($body['generator'] ?? null);
            // A body's purpose is written from the motivation, so only that one can be kept.
            $purpose = $body['purpose'] ?? null;
            if ($purpose !== null && $purpose !== $motivation) {
                $this->problems[] = Violation::error($path . '.purpose', sprintf('A "%s" purpose cannot be stored on a %s annotation', is_string($purpose) ? $purpose : 'list of', $motivation ?? 'this'), 'parse-purpose');
            }

            if ($type === 'SpecificResource') {
                $this->unknown($body, ['id', 'type', 'source', 'purpose', 'selector', 'label', 'generator'], $path);
                if (is_array($body['source'] ?? null)) {
                    $this->unknown($body['source'], ['id', 'type', 'partOf'], $path . '.source');
                }
                [$source, , $partOf] = self::reference($body['source'] ?? null);
                if ($source === null) {
                    $this->problems[] = Violation::error($path . '.source', 'The resource has no source', 'parse-body');
                    continue;
                }
                // A canvas of this site's gets its manifest from its ID; another site's is kept.
                $manifest = $partOf !== null && $this->ids->parseCanvas($source) === null ? $partOf : null;
                if ($manifest !== null && !is_string($this->config->getResourceManifest())) {
                    $this->problems[] = Violation::error($path . '.source.partOf', 'There is no field for the manifest of a linked canvas', 'parse-field');
                }
                $resourceManifests[] = $manifest;
                $selector = self::list($body['selector'] ?? null)[0] ?? null;
                if (is_array($selector) && ($selector['type'] ?? null) === 'FragmentSelector' && is_string($selector['value'] ?? null)) {
                    $source .= '#' . $selector['value'];
                } elseif ($selector !== null) {
                    $this->problems[] = Violation::error($path . '.selector', 'Only a media fragment can be stored on a resource', 'parse-selector');
                }
                $names = $this->resourceNames($body['label'] ?? null, $path . '.label');
                if ($this->config->hasResourceTitle()) {
                    $this->append($fields, $this->config->getResources(), ['uri' => $source, 'title' => $names[LanguageMap::NONE] ?? ''], $path);
                } else {
                    // No title to keep a language-neutral name in: it is the name in every language.
                    $this->append($fields, $this->config->getResources(), ['value' => $source], $path);
                    foreach (array_keys($this->config->getResourceLabel()) as $language) {
                        $names[$language] ??= $names[LanguageMap::NONE] ?? null;
                    }
                    $names = array_filter($names, static fn (?string $name): bool => $name !== null);
                    if (isset($names[LanguageMap::NONE]) && $this->config->getResourceLabel() === []) {
                        $this->problems[] = Violation::error($path . '.label', 'There is no field for the resource\'s name', 'parse-field');
                    }
                }
                $resourceNames[] = $names;
                $resourceGenerators[] = $generator;
                continue;
            }

            $this->unknown($body, ['id', 'type', 'value', 'language', 'format', 'purpose', 'generator'], $path);
            $value = $body['value'] ?? null;
            if (!is_string($value) || $value === '') {
                $this->problems[] = Violation::error($path . '.value', 'A TextualBody needs a value', 'parse-body');
                continue;
            }
            if (count(self::list($body['language'] ?? null)) > 1) {
                $this->problems[] = Violation::error($path . '.language', 'A text can be stored in one language only', 'parse-language');
            }
            $format = $body['format'] ?? null;
            if (is_string($format) && !$this->config->isFormatField() && $format !== $this->config->getFormat()) {
                $this->problems[] = Violation::error($path . '.format', sprintf('Only %s text can be stored, not %s', $this->config->getFormat(), $format), 'parse-format');
            }
            $language = self::list($body['language'] ?? null)[0] ?? LanguageMap::NONE;
            $language = is_string($language) ? $language : LanguageMap::NONE;
            $spec = $this->config->getBody()[$language] ?? null;
            if ($spec === null) {
                $this->problems[] = Violation::error($path . '.language', sprintf('There is no field for text in "%s"', $language), 'parse-language');
                continue;
            }
            $this->append($fields, $spec, ['value' => $value], $path);
            if (is_string($body['format'] ?? null) && $this->config->isFormatField()) {
                $this->set($fields, $this->config->getFormat(), [['value' => $body['format']]], $path . '.format');
                $formatGiven = true;
            }
            if (!array_key_exists($language, $generators)) {
                $generators[$language] = $generator;
            } elseif ($generators[$language] !== $generator) {
                $this->problems[] = Violation::error($path . '.generator', sprintf('All "%s" text must have the same generator', $language), 'parse-generator');
            }
        }

        // Languages can share a generator field (one field for all the text). It keeps the model
        // that wrote any of that text, so two different models cannot both be stored in it.
        /** @var array<string, array{spec: FieldSpec|null, names: list<string>}> $byField */
        $byField = [];
        foreach ($generators as $language => $generator) {
            $spec = $this->config->getGenerator()[$language] ?? $this->config->getGenerator()[LanguageMap::NONE] ?? null;
            $field = is_string($spec) ? $spec : 'language:' . $language;
            $byField[$field]['spec'] = $spec;
            $byField[$field]['names'] ??= [];
            if ($generator !== null && !in_array($generator, $byField[$field]['names'], true)) {
                $byField[$field]['names'][] = $generator;
            }
        }
        foreach ($byField as $field) {
            if (count($field['names']) > 1) {
                $this->problems[] = Violation::error('body.generator', sprintf('All the text must have the same generator, %s given', implode(' and ', $field['names'])), 'parse-generator');
            } elseif ($field['names'] !== []) {
                $this->set($fields, $field['spec'], [['value' => $field['names'][0]]], 'body.generator');
            }
        }
        if (array_filter($resourceGenerators) !== []) {
            $this->set($fields, $this->config->getResourceGenerator(), array_map(static fn (?string $g): array => ['value' => $g ?? ''], $resourceGenerators), 'body.generator');
        }
        if (array_filter($resourceManifests) !== [] && is_string($this->config->getResourceManifest())) {
            $this->set($fields, $this->config->getResourceManifest(), array_map(static fn (?string $m): array => ['value' => $m ?? ''], $resourceManifests), 'body.source.partOf');
        }
        // A format field is always filled, also when there is no text (an identification, a
        // highlight with no reason), so it can be a required field.
        if ($this->config->isFormatField() && !$formatGiven) {
            $this->set($fields, $this->config->getFormat(), [['value' => AnnotationMappingConfig::DEFAULT_FORMAT]], 'body.format');
        }
        // Names in each language, lined up with the resources ('' where a resource has none).
        foreach ($this->config->getResourceLabel() as $language => $spec) {
            $values = array_map(static fn (array $names): string => $names[$language] ?? '', $resourceNames);
            if (array_filter($values) !== []) {
                $this->set($fields, $spec, array_map(static fn (string $v): array => ['value' => $v], $values), 'body.label.' . $language);
            }
        }
    }

    /**
     * A resource's label as one name per language: "none" is the link title, other languages need
     * a resourceLabel() field.
     *
     * @return array<string, string>
     */
    private function resourceNames(mixed $label, string $path): array
    {
        if (is_string($label)) {
            $label = [LanguageMap::NONE => [$label]];
        }
        if (!is_array($label)) {
            return [];
        }
        $names = [];
        foreach ($label as $language => $values) {
            $values = array_values(array_filter(self::list($values), static fn (mixed $v): bool => is_string($v) && $v !== ''));
            $language = (string) $language;
            if ($values === []) {
                continue;
            }
            if ($language !== LanguageMap::NONE && !isset($this->config->getResourceLabel()[$language])) {
                $this->problems[] = Violation::error($path . '.' . $language, sprintf('There is no field for a resource name in "%s"', $language), 'parse-language');
                continue;
            }
            if (count($values) > 1) {
                $this->problems[] = Violation::error($path . '.' . $language, sprintf('A resource has one name per language, %d given', count($values)), 'parse-label');
            }
            /** @var string $name */
            $name = $values[0];
            $names[$language] = $name;
        }

        return $names;
    }

    /**
     * @return array{0: string, 1: string}|null the selector type and value
     */
    private function selector(mixed $selector): ?array
    {
        $type = is_array($selector) ? ($selector['type'] ?? null) : null;
        $value = is_array($selector) ? ($selector['value'] ?? null) : null;

        return match (true) {
            $type === 'FragmentSelector' && is_string($value) => ['fragment', $value],
            $type === 'SvgSelector' && is_string($value) => ['svg', $value],
            $type === 'PointSelector' && is_int($selector['x'] ?? null) && is_int($selector['y'] ?? null) => ['point', $selector['x'] . ',' . $selector['y']],
            default => $this->unknownSelector($type),
        };
    }

    private function unknownSelector(mixed $type): null
    {
        $this->problems[] = Violation::error('target.selector', sprintf('A %s selector cannot be stored', is_string($type) ? $type : 'untyped'), 'parse-selector');

        return null;
    }

    private function sameItem(?string $given, string $found): string
    {
        if ($given !== null && $given !== $found) {
            $this->problems[] = Violation::error('target', sprintf('The target is on item %s, not %s', $found, $given), 'parse-item');
        }

        return $found;
    }

    /**
     * Replaces a field's values. A "field.property" spec sets that property of the field's items,
     * one value per item in order, so several specs can fill one compound field.
     *
     * @param FieldValues $fields
     * @param FieldSpec|null $spec
     * @param list<array<string, string|int>> $values
     */
    private function set(array &$fields, string|\Closure|null $spec, array $values, string $path): void
    {
        if (!is_string($spec)) {
            $this->problems[] = Violation::error($path, 'There is no field to store this in', 'parse-field');

            return;
        }
        $property = FieldReader::property($spec);
        if ($property === null) {
            $fields[$spec] = $values;

            return;
        }
        [$field, $name] = $property;
        $fields[$field] ??= [];
        foreach (array_keys($fields[$field]) as $i) {
            unset($fields[$field][$i][$name]);
        }
        foreach ($values as $i => $value) {
            $fields[$field][$i][$name] = self::column($name, $value);
        }
    }

    /**
     * Adds one value to a field. A "field.property" spec adds an item with that property.
     *
     * @param FieldValues $fields
     * @param FieldSpec|null $spec
     * @param array<string, string|int> $value
     */
    private function append(array &$fields, string|\Closure|null $spec, array $value, string $path): void
    {
        if (!is_string($spec)) {
            $this->problems[] = Violation::error($path, 'There is no field to store this in', 'parse-field');

            return;
        }
        $property = FieldReader::property($spec);
        if ($property === null) {
            $fields[$spec][] = $value;
        } else {
            $fields[$property[0]][] = [$property[1] => self::column($property[1], $value)];
        }
    }

    /**
     * An item's value as one property: a reference's numeric ID as an integer, as Drupal gives it.
     *
     * @param array<string, string|int> $item e.g. ['value' => '9876']
     */
    private static function column(string $property, array $item): string|int
    {
        $value = reset($item);
        $value = $value === false ? '' : $value;

        return $property === 'target_id' && is_string($value) && preg_match('/^\d+$/', $value) === 1 ? (int) $value : $value;
    }

    /**
     * Reports each property of $object that has nowhere to be stored.
     *
     * @param array<mixed> $object
     * @param list<string> $known
     */
    private function unknown(array $object, array $known, string $path): void
    {
        foreach (array_keys($object) as $property) {
            if (!in_array($property, $known, true)) {
                $this->problems[] = Violation::error(
                    ($path === '' ? '' : $path . '.') . $property,
                    sprintf('"%s" cannot be stored, so it would be lost', $property),
                    'parse-unknown',
                );
            }
        }
    }

    private function fail(): void
    {
        if ($this->problems !== []) {
            $problems = $this->problems;
            $this->problems = [];

            throw new InvalidResourceException($problems);
        }
    }

    /**
     * A string id, or an object's id, type and the id of its first partOf.
     *
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private static function reference(mixed $value): array
    {
        if (is_string($value)) {
            return [$value, null, null];
        }
        if (!is_array($value)) {
            return [null, null, null];
        }
        $partOf = self::list($value['partOf'] ?? null)[0] ?? null;
        $partOf = is_array($partOf) ? ($partOf['id'] ?? null) : $partOf;

        return [
            is_string($value['id'] ?? null) ? $value['id'] : null,
            is_string($value['type'] ?? null) ? $value['type'] : null,
            is_string($partOf) ? $partOf : null,
        ];
    }

    private static function generator(mixed $generator): ?string
    {
        $name = is_array($generator) ? ($generator['name'] ?? $generator['id'] ?? null) : $generator;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * JSON-LD allows one value or an array of them.
     *
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        return match (true) {
            $value === null => [],
            is_array($value) && array_is_list($value) => $value,
            default => [$value],
        };
    }
}
