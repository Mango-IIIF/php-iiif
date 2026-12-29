<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Model\Content\Measure;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * The reverse of AnnotationMapper: turns a W3C / IIIF annotation (e.g. one an annotation editor
 * sends to be saved) into entity field values, using the same AnnotationMappingConfig. No HTTP and
 * no storage: the caller saves the fields.
 *
 * Only fields given by name can be written; Closure specs (and the key, creator, dates and
 * moderation status, which the site sets itself) are skipped. Every configured field is returned,
 * empty ones as [], so saving the result replaces what was there.
 *
 * Anything that has no field to go in is an error, never dropped: several motivations or targets,
 * text in a language without a field, an unknown body or selector type.
 *
 * @phpstan-import-type FieldSpec from FieldReader
 * @phpstan-type FieldValues array<string, list<array<string, string|int>>>
 */
final readonly class AnnotationParser
{
    public function __construct(
        private IdStrategy $ids,
        private AnnotationMappingConfig $config,
    ) {
    }

    /**
     * @param array<string, mixed>|string $annotation the annotation as JSON or decoded JSON
     * @param string|int|null $item the item being annotated, if it cannot be derived from the target URI
     * @param Manifest|list<string>|null $manifest the item's Manifest or canvas IDs, for target validation
     *
     * @return FieldValues
     *
     * @throws InvalidResourceException listing everything that cannot be stored
     */
    public function parse(array|string $annotation, string|int|null $item = null, Manifest|array|null $manifest = null): array
    {
        /** @var list<Violation> $problems */
        $problems = [];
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
        // id, creator, dates and moderation status are the site's to set, so they are accepted and discarded.
        $this->unknown($problems, $annotation, [
            '@context', 'id', 'type', 'motivation', 'label', 'body', 'target',
            'creator', 'created', 'modified', 'generator',
            'schema:creativeWorkStatus', 'http://schema.org/creativeWorkStatus', 'https://schema.org/creativeWorkStatus',
        ], '');

        $motivations = self::list($annotation['motivation'] ?? null);
        $motivation = null;
        if (count($motivations) !== 1 || !is_string($motivations[0])) {
            $problems[] = Violation::error('motivation', sprintf('An annotation must have exactly one motivation, %d given', count($motivations)), 'parse-motivation');
        } else {
            $motivation = $motivations[0];
            $this->set($problems, $fields, $this->config->getMotivation(), [['value' => $motivation]], 'motivation');
        }

        if (isset($annotation['generator'])) {
            $generator = self::generator($annotation['generator']);
            if ($generator === null || trim($generator) === '') {
                $problems[] = Violation::error('generator', 'Expected a software name or id', 'parse-generator');
            } else {
                $this->set($problems, $fields, $this->config->getAnnotationGenerator(), [['value' => $generator]], 'generator');
            }
        }
        $this->target($problems, $fields, $annotation['target'] ?? null, $item === null ? null : (string) $item, $manifest);
        $this->label($problems, $fields, $annotation['label'] ?? null);
        $this->bodies($problems, $fields, self::list($annotation['body'] ?? null), $motivation);

        if ($problems !== []) {
            throw new InvalidResourceException($problems);
        }

        return $fields;
    }

    /**
     * Extracts the client-supplied version timestamp (`modified`, falling back to `created`) from
     * an annotation payload for optional optimistic-concurrency checks. Returns null when absent
     * or unreadable.
     *
     * @param array<string, mixed>|string $annotation
     */
    public function version(array|string $annotation): ?\DateTimeImmutable
    {
        if (is_string($annotation)) {
            try {
                $annotation = json_decode($annotation, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
        }
        if (!is_array($annotation)) {
            return null;
        }

        return self::parseTimestamp($annotation['modified'] ?? $annotation['created'] ?? null);
    }

    /**
     * Parses a Unix timestamp or ISO-8601 date string into UTC for concurrency checks.
     */
    public static function parseTimestamp(mixed $value): ?\DateTimeImmutable
    {
        if (is_int($value)) {
            return (new \DateTimeImmutable('@' . $value))->setTimezone(new \DateTimeZone('UTC'));
        }
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^-?\d+$/', $trimmed) === 1) {
            return (new \DateTimeImmutable('@' . $trimmed))->setTimezone(new \DateTimeZone('UTC'));
        }
        $navDate = IsoDate::toNavDate($trimmed);

        return $navDate?->toDateTime();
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
            $config->getAnnotationGenerator(), $config->getClassification(), $config->getBodyPurpose(),
            $config->getResources(), $config->getResourceGenerator(), $config->getResourceManifest(), $config->getResourceFormat(),
            ...array_values($config->getResourceLabel()),
            $config->isFormatField() ? $config->getFormat() : null,
        ];
        foreach ($specs as $spec) {
            if (is_string($spec)) {
                $fields[FieldReader::property($spec)[0] ?? $spec] = [];
            }
        }
    }

    /**
     * @param list<Violation> $problems
     * @param FieldValues $fields
     * @param Manifest|list<string>|null $manifest
     */
    private function target(array &$problems, array &$fields, mixed $target, ?string $item, Manifest|array|null $manifest): void
    {
        $targets = self::list($target);
        if (count($targets) !== 1) {
            $problems[] = Violation::error('target', sprintf('An annotation must have exactly one target, %d given', count($targets)), 'parse-target');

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
            $this->unknown($problems, $target, ['id', 'type', 'source', 'selector'], 'target');
            if (is_array($target['source'] ?? null)) {
                $this->unknown($problems, $target['source'], ['id', 'type', 'partOf'], 'target.source');
            }
            [$source, $sourceType, $partOf] = self::reference($target['source'] ?? null);
            $selectors = self::list($target['selector'] ?? null);
            if (count($selectors) > 1) {
                $problems[] = Violation::error('target.selector', 'Only one selector can be stored', 'parse-selector');
            } elseif ($selectors !== []) {
                $selector = $this->selector($problems, $selectors[0]);
            } elseif ($source !== null && str_contains($source, '#')) {
                [$source, $fragment] = explode('#', $source, 2);
                $selector = $fragment === '' ? null : ['fragment', $fragment];
            }
        } else {
            if (is_array($target)) {
                $this->unknown($problems, $target, ['id', 'type', 'partOf'], 'target');
            }
            [$source, $sourceType, $partOf] = self::reference($target);
            if ($source !== null && str_contains($source, '#')) {
                [$source, $fragment] = explode('#', $source, 2);
                $selector = $fragment === '' ? null : ['fragment', $fragment];
            }
        }
        if ($source === null || $source === '') {
            $problems[] = Violation::error('target', 'The target has no id', 'parse-target');

            return;
        }

        $manifestItem = $this->ids->parseManifest($source);
        $canvas = $this->ids->parseCanvas($source);
        if ($manifestItem !== null || $sourceType === 'Manifest' || ($sourceType === null && $manifest instanceof Manifest && $source === $manifest->getId())) {
            if ($selector !== null) {
                $problems[] = Violation::error('target.selector', 'A selector needs a canvas to select from', 'parse-selector');
            }
            if ($manifest instanceof Manifest && $source !== $manifest->getId()) {
                $problems[] = Violation::error('target', sprintf('The target is not the manifest "%s"', $manifest->getId()), 'parse-target-manifest');
            }
            if ($manifestItem !== null) {
                $item = $this->sameItem($problems, $item, $manifestItem);
            } else {
                $this->set($problems, $fields, $this->config->getTargetManifest(), [['value' => $source]], 'target');
            }
        } else {
            $hasCanvas = match (true) {
                $manifest instanceof Manifest => $manifest->canvas($source) !== null,
                is_array($manifest) => in_array($source, $manifest, true),
                default => true,
            };
            if (!$hasCanvas) {
                $problems[] = Violation::error('target', sprintf('Canvas "%s" is not in the item\'s manifest', $source), 'parse-target-canvas');
            }
            if ($manifest instanceof Manifest && $partOf !== null && $partOf !== $manifest->getId()) {
                $problems[] = Violation::error('target.source.partOf', sprintf('The canvas does not belong to manifest "%s"', $partOf), 'parse-target-manifest');
            }
            if ($canvas !== null) {
                $item = $this->sameItem($problems, $item, $canvas['item']);
                $this->set($problems, $fields, $this->config->getTargetCanvas(), [['value' => $canvas['key']]], 'target');
            } else {
                $this->set($problems, $fields, $this->config->getTargetUri(), [['value' => $source]], 'target');
                $partOf ??= $manifest instanceof Manifest ? $manifest->getId() : null;
                if ($partOf !== null && is_string($this->config->getTargetManifest())) {
                    $this->set($problems, $fields, $this->config->getTargetManifest(), [['value' => $partOf]], 'target.source.partOf');
                }
            }
        }
        if ($item === null) {
            $problems[] = Violation::error('target', sprintf('Cannot tell which item "%s" belongs to', $source), 'parse-item');
        } else {
            $this->set($problems, $fields, $this->config->getItem(), [['target_id' => self::id($item)]], 'target');
        }
        if ($selector !== null) {
            // With no type field, the type is worked out from the value when it is read back.
            if ($this->config->getSelectorType() !== null) {
                $this->set($problems, $fields, $this->config->getSelectorType(), [['value' => $selector[0]]], 'target.selector');
            }
            $this->set($problems, $fields, $this->config->getSelectorValue(), [['value' => $selector[1]]], 'target.selector');
        }
    }

    /**
     * @param list<Violation> $problems
     * @param FieldValues $fields
     */
    private function label(array &$problems, array &$fields, mixed $label): void
    {
        if ($label === null) {
            return;
        }
        $label = self::languageValues($label);
        if ($label === null) {
            $problems[] = Violation::error('label', 'The label must be a language map', 'parse-label');

            return;
        }
        foreach ($label as $language => $values) {
            $spec = $this->config->getLabel()[$language] ?? null;
            if ($spec === null) {
                $problems[] = Violation::error('label.' . $language, sprintf('There is no field for a label in "%s"', $language), 'parse-language');
                continue;
            }
            $this->set($problems, $fields, $spec, self::values($values), 'label.' . $language);
        }
    }

    /**
     * @param list<Violation> $problems
     * @param FieldValues $fields
     * @param list<mixed> $bodies
     */
    private function bodies(array &$problems, array &$fields, array $bodies, ?string $motivation): void
    {
        /** @var array<string, string|null> $generators language => the generator of its first body */
        $generators = [];
        $resourceGenerators = [];
        $resourceManifests = [];
        $resourceFormats = [];
        $formatGiven = false;
        $purposeSpec = $this->config->getBodyPurpose();
        $firstText = true;
        $textPurpose = null;
        /** @var list<array<string, string>> $resourceNames language => name, per resource */
        $resourceNames = [];
        // A Choice of texts in different languages (IIIF Cookbook recipe 0346) is stored like
        // one text body per language.
        $expanded = [];
        foreach ($bodies as $i => $body) {
            if (is_array($body) && ($body['type'] ?? null) === 'Choice') {
                $this->unknown($problems, $body, ['type', 'items'], sprintf('body[%d]', $i));
                foreach (self::list($body['items'] ?? null) as $j => $item) {
                    if (!is_array($item) || ($item['type'] ?? null) !== 'TextualBody') {
                        $problems[] = Violation::error(sprintf('body[%d].items[%d]', $i, $j), 'A Choice can only be stored when it offers the same text in different languages', 'parse-choice');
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
            if (!is_array($body) || !in_array($type, ['TextualBody', 'SpecificResource', 'Text'], true)) {
                $problems[] = Violation::error($path, sprintf('A body of type %s cannot be stored; use TextualBody, SpecificResource or Text', is_string($type) ? $type : 'untyped'), 'parse-body');
                continue;
            }
            /** @var array<string, mixed> $body */
            $generator = self::generator($body['generator'] ?? null);
            $purpose = $body['purpose'] ?? null;
            if ($type === 'TextualBody' && $purpose === Motivation::Classifying->value
                && ($purpose !== $motivation || $this->config->getClassification() !== null)) {
                $this->classification($problems, $fields, $body, $path);
                continue;
            }
            if ($purpose !== null && $purpose !== $motivation && ($type !== 'TextualBody' || $purposeSpec === null)) {
                $problems[] = Violation::error($path . '.purpose', sprintf('A "%s" purpose cannot be stored on a %s annotation', is_string($purpose) ? $purpose : 'list of', $motivation ?? 'this'), 'parse-purpose');
            }

            if ($type === 'SpecificResource' || $type === 'Text') {
                $sourceObject = $body['source'] ?? null;
                if ($type === 'Text') {
                    $this->unknown($problems, $body, ['id', 'type', 'format', 'purpose', 'label', 'generator'], $path);
                    $sourceObject = $body;
                } else {
                    $this->unknown($problems, $body, ['id', 'type', 'source', 'purpose', 'selector', 'label', 'generator'], $path);
                    if (is_array($sourceObject)) {
                        $this->unknown($problems, $sourceObject, ($sourceObject['type'] ?? null) === 'Text' ? ['id', 'type', 'format'] : ['id', 'type', 'partOf'], $path . '.source');
                    }
                }
                [$source, $sourceType, $partOf] = self::reference($sourceObject);
                if ($source === null || $source === '') {
                    $problems[] = Violation::error($path . '.source', 'The resource has no source', 'parse-body');
                    continue;
                }
                $formatPath = $path . ($type === 'Text' ? '.format' : '.source.format');
                $format = $sourceType === 'Text' && is_array($sourceObject) ? ($sourceObject['format'] ?? null) : null;
                if ($format !== null) {
                    if (!is_string($format)) {
                        $problems[] = Violation::error($formatPath, 'Expected a media type string', 'parse-format');
                        $format = null;
                    } else {
                        try {
                            Measure::mediaType('Text', $format);
                        } catch (InvalidArgumentException $e) {
                            $problems[] = Violation::error($formatPath, $e->getMessage(), 'parse-format');
                        }
                        if (!is_string($this->config->getResourceFormat())) {
                            $problems[] = Violation::error($formatPath, 'There is no field for the format of a linked Text resource', 'parse-field');
                        }
                    }
                }
                // A canvas of this site's gets its manifest from its ID; another site's is kept.
                $manifest = $partOf !== null && $this->ids->parseCanvas($source) === null ? $partOf : null;
                if ($manifest !== null && !is_string($this->config->getResourceManifest())) {
                    $problems[] = Violation::error($path . '.source.partOf', 'There is no field for the manifest of a linked canvas', 'parse-field');
                }
                $resourceManifests[] = $manifest;
                $resourceFormats[] = $format;
                $selector = self::list($body['selector'] ?? null)[0] ?? null;
                if ($format === null && is_array($selector) && ($selector['type'] ?? null) === 'FragmentSelector' && is_string($selector['value'] ?? null)) {
                    $source .= '#' . $selector['value'];
                } elseif ($selector !== null) {
                    $problems[] = Violation::error($path . '.selector', 'Only media fragments on unformatted resources can be stored', 'parse-selector');
                }
                $names = $this->resourceNames($problems, $body['label'] ?? null, $path . '.label');
                if ($this->config->hasResourceTitle()) {
                    $this->append($problems, $fields, $this->config->getResources(), ['uri' => $source, 'title' => $names[LanguageMap::NONE] ?? ''], $path);
                } else {
                    // No title to keep a language-neutral name in: it is the name in every language.
                    $this->append($problems, $fields, $this->config->getResources(), ['value' => $source], $path);
                    foreach (array_keys($this->config->getResourceLabel()) as $language) {
                        $names[$language] ??= $names[LanguageMap::NONE] ?? null;
                    }
                    $names = array_filter($names, static fn (?string $name): bool => $name !== null);
                    if (isset($names[LanguageMap::NONE]) && $this->config->getResourceLabel() === []) {
                        $problems[] = Violation::error($path . '.label', 'There is no field for the resource\'s name', 'parse-field');
                    }
                }
                $resourceNames[] = $names;
                $resourceGenerators[] = $generator;
                continue;
            }

            $this->unknown($problems, $body, ['id', 'type', 'value', 'language', 'format', 'purpose', 'generator'], $path);
            if ($purposeSpec !== null) {
                if ($purpose !== null && (!is_string($purpose) || trim($purpose) === '')) {
                    $problems[] = Violation::error($path . '.purpose', 'Expected a single purpose string', 'parse-purpose');
                } elseif ($firstText) {
                    $textPurpose = $purpose;
                    if ($purpose !== null) {
                        $this->set($problems, $fields, $purposeSpec, [['value' => $purpose]], $path . '.purpose');
                    }
                } elseif ($purpose !== $textPurpose) {
                    $problems[] = Violation::error($path . '.purpose', 'All main text bodies must have the same purpose', 'parse-purpose');
                }
                $firstText = false;
            }
            $value = $body['value'] ?? null;
            if (!is_string($value) || $value === '') {
                $problems[] = Violation::error($path . '.value', 'A TextualBody needs a value', 'parse-body');
                continue;
            }
            $languages = self::list($body['language'] ?? null);
            if (count($languages) > 1) {
                $problems[] = Violation::error($path . '.language', 'A text can be stored in one language only', 'parse-language');
            }
            $format = $body['format'] ?? null;
            if (is_string($format) && !$this->config->isFormatField() && $format !== $this->config->getFormat()) {
                $problems[] = Violation::error($path . '.format', sprintf('Only %s text can be stored, not %s', $this->config->getFormat(), $format), 'parse-format');
            }
            $language = is_string($languages[0] ?? null) ? $languages[0] : LanguageMap::NONE;
            $spec = $this->config->getBody()[$language] ?? null;
            if ($spec === null) {
                $problems[] = Violation::error($path . '.language', sprintf('There is no field for text in "%s"', $language), 'parse-language');
                continue;
            }
            $this->append($problems, $fields, $spec, ['value' => $value], $path);
            if (is_string($format) && $this->config->isFormatField()) {
                $this->set($problems, $fields, $this->config->getFormat(), [['value' => $format]], $path . '.format');
                $formatGiven = true;
            }
            if (!array_key_exists($language, $generators)) {
                $generators[$language] = $generator;
            } elseif ($generators[$language] !== $generator) {
                $problems[] = Violation::error($path . '.generator', sprintf('All "%s" text must have the same generator', $language), 'parse-generator');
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
                $problems[] = Violation::error('body.generator', sprintf('All the text must have the same generator, %s given', implode(' and ', $field['names'])), 'parse-generator');
            } elseif ($field['names'] !== []) {
                $this->set($problems, $fields, $field['spec'], [['value' => $field['names'][0]]], 'body.generator');
            }
        }
        if (array_filter($resourceGenerators) !== []) {
            $this->set($problems, $fields, $this->config->getResourceGenerator(), self::values($resourceGenerators), 'body.generator');
        }
        // A missing manifest or format field was reported for the body that had one.
        if (array_filter($resourceManifests) !== [] && is_string($this->config->getResourceManifest())) {
            $this->set($problems, $fields, $this->config->getResourceManifest(), self::values($resourceManifests), 'body.source.partOf');
        }
        if (array_filter($resourceFormats) !== [] && is_string($this->config->getResourceFormat())) {
            $this->set($problems, $fields, $this->config->getResourceFormat(), self::values($resourceFormats), 'body.format');
        }
        // A format field is always filled, also when there is no text (an identification, a
        // highlight with no reason), so it can be a required field.
        if ($this->config->isFormatField() && !$formatGiven) {
            $this->set($problems, $fields, $this->config->getFormat(), [['value' => AnnotationMappingConfig::DEFAULT_FORMAT]], 'body.format');
        }
        // Names in each language, lined up with the resources ('' where a resource has none).
        foreach ($this->config->getResourceLabel() as $language => $spec) {
            $values = array_map(static fn (array $names): ?string => $names[$language] ?? null, $resourceNames);
            if (array_filter($values) !== []) {
                $this->set($problems, $fields, $spec, self::values($values), 'body.label.' . $language);
            }
        }
    }

    /**
     * @param list<Violation> $problems
     * @param FieldValues $fields
     * @param array<string, mixed> $body
     */
    private function classification(array &$problems, array &$fields, array $body, string $path): void
    {
        $this->unknown($problems, $body, ['id', 'type', 'value', 'language', 'format', 'purpose'], $path);
        if (!in_array(self::list($body['language'] ?? null), [[], [LanguageMap::NONE]], true)
            || ($body['format'] ?? AnnotationMappingConfig::DEFAULT_FORMAT) !== AnnotationMappingConfig::DEFAULT_FORMAT) {
            $problems[] = Violation::error($path, 'A classification must be plain text without a language', 'parse-classification');
        }
        $value = $body['value'] ?? null;
        if (!is_string($value) || $value === '') {
            $problems[] = Violation::error($path . '.value', 'A classification needs a value', 'parse-body');
        } else {
            $this->append($problems, $fields, $this->config->getClassification(), ['value' => $value], $path);
        }
    }

    /**
     * A resource's label as one name per language: "none" is the link title, other languages need
     * a resourceLabel() field.
     *
     * @param list<Violation> $problems
     *
     * @return array<string, string>
     */
    private function resourceNames(array &$problems, mixed $label, string $path): array
    {
        $names = [];
        foreach (self::languageValues($label) ?? [] as $language => $values) {
            if ($language !== LanguageMap::NONE && !isset($this->config->getResourceLabel()[$language])) {
                $problems[] = Violation::error($path . '.' . $language, sprintf('There is no field for a resource name in "%s"', $language), 'parse-language');
                continue;
            }
            if (count($values) > 1) {
                $problems[] = Violation::error($path . '.' . $language, sprintf('A resource has one name per language, %d given', count($values)), 'parse-label');
            }
            $names[$language] = $values[0];
        }

        return $names;
    }

    /**
     * A label (a language map, or a plain string as language-neutral) as its non-empty strings per
     * language, or null if it is neither.
     *
     * @return array<string, non-empty-list<string>>|null
     */
    private static function languageValues(mixed $label): ?array
    {
        if (is_string($label)) {
            $label = [LanguageMap::NONE => [$label]];
        }
        if (!is_array($label)) {
            return null;
        }
        $out = [];
        foreach ($label as $language => $values) {
            /** @var list<string> $strings */
            $strings = array_values(array_filter(self::list($values), static fn (mixed $v): bool => is_string($v) && $v !== ''));
            if ($strings !== []) {
                $out[(string) $language] = $strings;
            }
        }

        return $out;
    }

    /**
     * Values as field items; null (a gap in a list lined up with the resources) becomes ''.
     *
     * @param list<string|null> $values
     *
     * @return list<array{value: string}>
     */
    private static function values(array $values): array
    {
        return array_map(static fn (?string $v): array => ['value' => $v ?? ''], $values);
    }

    /**
     * @param list<Violation> $problems
     *
     * @return array{0: string, 1: string}|null the selector type and value
     */
    private function selector(array &$problems, mixed $selector): ?array
    {
        if (!is_array($selector)) {
            return $this->unknownSelector($problems, null);
        }
        /** @var array<string, mixed> $selector */
        $type = $selector['type'] ?? null;
        $value = $selector['value'] ?? null;

        return match (true) {
            $type === 'FragmentSelector' && is_string($value) => ['fragment', $value],
            $type === 'SvgSelector' && is_string($value) => ['svg', $value],
            $type === 'PointSelector' => $this->point($problems, $selector),
            $type === 'ImageApiSelector' => $this->imageApi($problems, $selector),
            default => $this->unknownSelector($problems, $type),
        };
    }

    /**
     * @param list<Violation> $problems
     * @param array<string, mixed> $selector
     *
     * @return array{0: string, 1: string}|null
     */
    private function imageApi(array &$problems, array $selector): ?array
    {
        $this->unknown($problems, $selector, ['type', 'region', 'size', 'rotation', 'quality', 'format'], 'target.selector');
        $params = [];
        foreach (['region', 'size', 'rotation', 'quality', 'format'] as $key) {
            if (!array_key_exists($key, $selector) || $selector[$key] === null) {
                continue;
            }
            if (!is_string($selector[$key]) || $selector[$key] === '') {
                $problems[] = Violation::error('target.selector.' . $key, sprintf('ImageApiSelector "%s" must be a non-empty string', $key), 'parse-selector');

                return null;
            }
            $params[$key] = $selector[$key];
        }
        if ($params === []) {
            $problems[] = Violation::error('target.selector', 'ImageApiSelector needs at least one of region, size, rotation, quality and format', 'parse-selector');

            return null;
        }

        return ['image-api', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * @param list<Violation> $problems
     * @param array<string, mixed> $selector
     *
     * @return array{0: string, 1: string}|null
     */
    private function point(array &$problems, array $selector): ?array
    {
        $this->unknown($problems, $selector, ['type', 'x', 'y', 't'], 'target.selector');
        $x = $selector['x'] ?? null;
        $y = $selector['y'] ?? null;
        $t = $selector['t'] ?? null;
        $hasPosition = is_int($x) && is_int($y) && $x >= 0 && $y >= 0;
        $hasTime = (is_int($t) || is_float($t)) && is_finite($t) && $t >= 0;
        if ((!$hasPosition && ($x !== null || $y !== null)) || (!$hasTime && $t !== null) || (!$hasPosition && !$hasTime)) {
            $problems[] = Violation::error('target.selector', 'A PointSelector needs nonnegative integer x and y, a nonnegative numeric t, or both', 'parse-selector');

            return null;
        }

        $position = $hasPosition ? $x . ',' . $y : ',';
        $time = $hasTime ? ',' . json_encode($t == 0 ? 0 : $t, JSON_THROW_ON_ERROR) : '';

        return ['point', $position . $time];
    }

    /**
     * @param list<Violation> $problems
     */
    private function unknownSelector(array &$problems, mixed $type): null
    {
        $problems[] = Violation::error('target.selector', sprintf('A %s selector cannot be stored', is_string($type) ? $type : 'untyped'), 'parse-selector');

        return null;
    }

    /**
     * @param list<Violation> $problems
     */
    private function sameItem(array &$problems, ?string $given, string $found): string
    {
        if ($given !== null && $given !== $found) {
            $problems[] = Violation::error('target', sprintf('The target is on item %s, not %s', $found, $given), 'parse-item');
        }

        return $found;
    }

    /**
     * Replaces a field's values. A "field.property" spec sets that property of the field's items,
     * one value per item in order, so several specs can fill one compound field.
     *
     * @param list<Violation> $problems
     * @param FieldValues $fields
     * @param FieldSpec|null $spec
     * @param list<array<string, string|int>> $values
     */
    private function set(array &$problems, array &$fields, string|\Closure|null $spec, array $values, string $path): void
    {
        if (!is_string($spec)) {
            $problems[] = Violation::error($path, 'There is no field to store this in', 'parse-field');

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
     * @param list<Violation> $problems
     * @param FieldValues $fields
     * @param FieldSpec|null $spec
     * @param array<string, string|int> $value
     */
    private function append(array &$problems, array &$fields, string|\Closure|null $spec, array $value, string $path): void
    {
        if (!is_string($spec)) {
            $problems[] = Violation::error($path, 'There is no field to store this in', 'parse-field');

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

        return $property === 'target_id' ? self::id($value) : $value;
    }

    /**
     * A numeric reference ID as an integer, as Drupal gives it.
     */
    private static function id(string|int $value): string|int
    {
        return is_string($value) && preg_match('/^\d+$/', $value) === 1 ? (int) $value : $value;
    }

    /**
     * Reports each property of $object that has nowhere to be stored.
     *
     * @param list<Violation> $problems
     * @param array<mixed> $object
     * @param list<string> $known
     */
    private function unknown(array &$problems, array $object, array $known, string $path): void
    {
        foreach (array_keys($object) as $property) {
            if (!in_array($property, $known, true)) {
                $problems[] = Violation::error(
                    ($path === '' ? '' : $path . '.') . $property,
                    sprintf('"%s" cannot be stored, so it would be lost', $property),
                    'parse-unknown',
                );
            }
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
