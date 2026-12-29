<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Annotation\Agent;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\ImageApiSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\PointSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\Selector;
use Pcw\Iiif\Presentation\Annotation\Selector\SvgSelector;
use Pcw\Iiif\Presentation\Annotation\Software;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Reference;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * Maps annotation entities (Drupal-normalised arrays) to Annotations, following an
 * AnnotationMappingConfig. The motivation decides which fields are read (see
 * AnnotationMappingConfig::DEFAULT_RULES); check() reports fields that would be left out.
 *
 * @phpstan-import-type FieldSpec from FieldReader
 * @phpstan-import-type LanguageSpec from AnnotationMappingConfig
 */
final class AnnotationMapper
{
    public const GROUP_BY_CANVAS = 'canvas';
    public const GROUP_BY_MOTIVATION = 'motivation';
    public const GROUP_BY_ITEM = 'item';

    private const SECONDS_PATTERN = '[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?';
    private const POINT_PATTERN = '/^(?:(\d+),(\d+)(?:,(' . self::SECONDS_PATTERN . '))?|,,(' . self::SECONDS_PATTERN . '))$/D';

    public function __construct(
        private readonly IdStrategy $ids,
        private readonly AnnotationMappingConfig $config,
    ) {
    }

    /**
     * @param array<string, mixed> $entity
     *
     * @throws InvalidArgumentException if the entity has no item, key or motivation, or an invalid selector
     */
    public function map(array $entity): Annotation
    {
        $item = $this->item($entity) ?? throw new InvalidArgumentException('Annotation entity has no item');
        $key = FieldReader::string($entity, $this->config->getKey()) ?? throw new InvalidArgumentException('Annotation entity has no key');
        $motivation = $this->motivation($entity) ?? throw new InvalidArgumentException('Annotation entity has no motivation');
        $rule = $this->config->getRule($motivation);

        $annotation = Annotation::create($this->ids->annotation($item, $key), Motivation::tryFrom($motivation) ?? $motivation);

        if ($rule['label'] !== AnnotationMappingConfig::UNUSED) {
            $label = $this->languageMap($entity, $this->config->getLabel());
            $annotation->setLabel($label->isEmpty() ? null : $label);
        }
        if ($rule['body'] !== AnnotationMappingConfig::UNUSED) {
            $texts = $this->textBodies($entity);
            $languages = array_unique(array_map(static fn (TextualBody $b): ?string => $b->getLanguage(), $texts));
            if ($this->config->isTextChoice() && count($languages) > 1) {
                // The same text in several languages: viewers show one (IIIF Cookbook recipe 0346).
                $texts = [array_reduce($texts, static fn (Choice $choice, TextualBody $body): Choice => $choice->addItem($body), Choice::create())];
            }
            foreach ($texts as $body) {
                $annotation->addBody($body);
            }
        }
        $classification = $this->config->getClassification();
        if ($classification !== null) {
            foreach (FieldReader::values($entity, $classification) as $value) {
                $annotation->addBody(TextualBody::create((string) $value)->setPurpose(Motivation::Classifying));
            }
        }
        if ($rule['resources'] !== AnnotationMappingConfig::UNUSED) {
            foreach ($this->resourceBodies($entity, Motivation::tryFrom($motivation)) as $body) {
                $annotation->addBody($body);
            }
        }
        $annotation->setTarget($this->target($entity, $item));

        $creator = self::first($entity, $this->config->getCreator());
        if ($creator !== null) {
            $annotation->setCreator(Agent::person($creator, self::first($entity, $this->config->getCreatorName())));
        }
        $generator = self::first($entity, $this->config->getAnnotationGenerator());
        if ($generator !== null) {
            $annotation->setGenerator(Software::create($generator));
        }
        $created = self::date($entity, $this->config->getCreated());
        $modified = self::date($entity, $this->config->getModified());
        $annotation->setCreated($created);
        $annotation->setModified($modified == $created ? null : $modified);

        $status = self::first($entity, $this->config->getStatus());

        return $annotation->setStatus($status === null ? null : $this->config->getStatusMap()[$status] ?? null);
    }

    /**
     * Annotations grouped into pages, keyed by canvas id (the target manifest id for whole-manifest
     * annotations), by motivation, or by item (one page with all of an item's annotations, keyed by
     * the item). Page ids come from IdStrategy::annotationPage(), named after the canvas key
     * ("manifest" for the whole item, "external" for an external canvas), the motivation, or
     * "annotations" for an item's page.
     *
     * @param iterable<array<string, mixed>> $entities
     *
     * @return array<array-key, AnnotationPage> numeric item IDs become integer keys, as PHP makes them
     */
    public function mapPages(iterable $entities, string $groupBy = self::GROUP_BY_CANVAS): array
    {
        if (!in_array($groupBy, [self::GROUP_BY_CANVAS, self::GROUP_BY_MOTIVATION, self::GROUP_BY_ITEM], true)) {
            throw new InvalidArgumentException(sprintf('Unknown annotation grouping "%s"', $groupBy));
        }
        $pages = [];
        foreach ($entities as $entity) {
            $annotation = $this->map($entity);
            $item = (string) $this->item($entity);
            if ($groupBy === self::GROUP_BY_MOTIVATION) {
                $group = $name = (string) $this->motivation($entity);
            } elseif ($groupBy === self::GROUP_BY_ITEM) {
                [$group, $name] = [$item, 'annotations'];
            } else {
                [$group, $name] = $this->canvasGroup($entity, $item);
            }
            $pages[$group] ??= AnnotationPage::create($this->ids->annotationPage($item, $name));
            $pages[$group]->addItem($annotation);
        }

        return $pages;
    }

    /**
     * The stored entity's canonical UTC version timestamp (`modified` if present, otherwise
     * `created`), for optimistic-concurrency checks against a client's expected timestamp.
     *
     * @param array<string, mixed> $entity
     */
    public function timestamp(array $entity): ?\DateTimeImmutable
    {
        $date = self::date($entity, $this->config->getModified()) ?? self::date($entity, $this->config->getCreated());

        return $date?->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * What is wrong with an entity before it is saved or mapped: errors for missing or conflicting
     * values, and warnings for fields its motivation doesn't use (they would be left out). Paths
     * are field names.
     *
     * @param array<string, mixed> $entity
     *
     * @return list<Violation>
     */
    public function check(array $entity): array
    {
        $violations = [];
        $config = $this->config;

        if ($this->item($entity) === null) {
            $violations[] = Violation::error(self::name($config->getItem()), 'The annotation must have an item', 'mapping-item');
        }
        $motivation = $this->motivation($entity);
        if ($motivation === null) {
            $violations[] = Violation::error(self::name($config->getMotivation()), 'The annotation must have a motivation', 'mapping-motivation');

            return $violations;
        }

        $canvas = self::read($entity, $config->getTargetCanvas());
        $uri = self::read($entity, $config->getTargetUri());
        if ($canvas !== [] && $uri !== []) {
            $violations[] = Violation::error(self::name($config->getTargetUri()), 'Give a canvas key or a target URI, not both', 'mapping-target');
        }
        $typeSpec = $config->getSelectorType();
        $selectorType = self::read($entity, $typeSpec);
        $selectorValue = self::read($entity, $config->getSelectorValue());
        if ($typeSpec !== null && ($selectorType === []) !== ($selectorValue === [])) {
            $violations[] = Violation::error(self::name($config->getSelectorValue()), 'A selector needs both a type and a value', 'mapping-selector');
        } elseif ($selectorValue !== [] && $canvas === [] && $uri === []) {
            $violations[] = Violation::error(self::name($config->getSelectorValue()), 'A selector needs a canvas to select from', 'mapping-selector');
        } elseif ($selectorValue !== []) {
            try {
                self::selector(isset($selectorType[0]) ? (string) $selectorType[0] : null, (string) $selectorValue[0]);
            } catch (InvalidArgumentException $e) {
                $violations[] = Violation::error(self::name($config->getSelectorValue()), $e->getMessage(), 'mapping-selector');
            }
        }

        $rule = $config->getRule($motivation);
        array_push(
            $violations,
            ...$this->checkLanguages($entity, $config->getLabel(), $rule['label'], 'label', $motivation),
            ...$this->checkLanguages($entity, $config->getBody(), $rule['body'], 'text', $motivation),
        );

        $generatorUse = $rule['body'] === AnnotationMappingConfig::UNUSED ? AnnotationMappingConfig::UNUSED : AnnotationMappingConfig::OPTIONAL_MANY;
        array_push($violations, ...$this->checkLanguages($entity, $config->getGenerator(), $generatorUse, 'generator', $motivation));
        foreach ($config->getGenerator() as $language => $spec) {
            $bodySpecs = $language === LanguageMap::NONE ? $config->getBody() : array_intersect_key($config->getBody(), [$language => true]);
            $hasText = array_filter($bodySpecs, static fn (string|\Closure $s): bool => self::read($entity, $s) !== []) !== [];
            if ($generatorUse !== AnnotationMappingConfig::UNUSED && self::read($entity, $spec) !== [] && !$hasText) {
                $violations[] = Violation::warning(self::name($spec), $language === LanguageMap::NONE ? 'There is a generator but no text' : sprintf('There is a generator but no %s text', $language), 'mapping-generator');
            }
        }

        $resources = $config->getResources();
        $links = $resources === null ? [] : FieldReader::links($entity, $resources);
        array_push($violations, ...self::checkCount(count($links), $rule['resources'], self::name($resources), 'resource', $motivation));
        // Fields lined up with the resources: generators, and names in each language.
        $alignedSpecs = ['resource generators' => $config->getResourceGenerator(), 'resource manifests' => $config->getResourceManifest(), 'resource formats' => $config->getResourceFormat()];
        foreach ($config->getResourceLabel() as $language => $spec) {
            $alignedSpecs["resource names in $language"] = $spec;
        }
        foreach ($alignedSpecs as $what => $spec) {
            if ($spec === null) {
                continue;
            }
            if ($rule['resources'] === AnnotationMappingConfig::UNUSED) {
                // The resources' own warning covers their names and generators.
                if ($links === [] && self::read($entity, $spec) !== []) {
                    $violations[] = Violation::warning(self::name($spec), sprintf('%s annotations do not use resources, so this is left out', ucfirst($motivation)), 'mapping-unused');
                }
            } elseif (count(self::aligned($entity, $spec)) > count($links)) {
                $violations[] = Violation::warning(self::name($spec), sprintf('There are more %s than resources', $what), 'mapping-aligned');
            }
        }

        return $violations;
    }

    /**
     * @param array<string, mixed> $entity
     */
    private function item(array $entity): ?string
    {
        $spec = $this->config->getItem();

        return $spec === null ? null : FieldReader::string($entity, $spec, 'target_id', 'value');
    }

    /**
     * @param array<string, mixed> $entity
     */
    private function motivation(array $entity): ?string
    {
        $spec = $this->config->getMotivation();

        return ($spec === null ? null : FieldReader::string($entity, $spec)) ?? $this->config->getDefaultMotivation()?->value;
    }

    /**
     * @param array<string, mixed> $entity
     *
     * The motivation describes the text unless a separate body purpose is stored.
     *
     * @return list<TextualBody>
     */
    private function textBodies(array $entity): array
    {
        $format = $this->config->getFormat();
        if ($this->config->isFormatField()) {
            $format = FieldReader::string($entity, $format) ?? AnnotationMappingConfig::DEFAULT_FORMAT;
        }
        $generators = $this->config->getGenerator();
        $purpose = self::first($entity, $this->config->getBodyPurpose());

        $bodies = [];
        foreach ($this->config->getBody() as $language => $spec) {
            // A generator with no language (one field for all) applies to every language.
            $generatorSpec = $generators[$language] ?? $generators[LanguageMap::NONE] ?? null;
            $generator = $generatorSpec === null ? null : FieldReader::string($entity, $generatorSpec);
            foreach (FieldReader::values($entity, $spec) as $value) {
                $bodies[] = TextualBody::create((string) $value, $language === LanguageMap::NONE ? null : $language, $format)
                    ->setPurpose($purpose)
                    ->setGenerator($generator === null ? null : Software::create($generator));
            }
        }

        return $bodies;
    }

    /**
     * @param array<string, mixed> $entity
     *
     * @return list<SpecificResource>
     */
    private function resourceBodies(array $entity, ?Motivation $motivation): array
    {
        $resources = $this->config->getResources();
        if ($resources === null) {
            return [];
        }
        $generators = self::aligned($entity, $this->config->getResourceGenerator());
        $manifests = self::aligned($entity, $this->config->getResourceManifest());
        $formats = self::aligned($entity, $this->config->getResourceFormat());
        $names = array_map(static fn (string|\Closure $spec): array => FieldReader::aligned($entity, $spec), $this->config->getResourceLabel());
        // Identifying says which entity is meant; a link or a tag's entity needs no purpose (recipes 0022, 0258).
        $purpose = $motivation === Motivation::Identifying ? $motivation : null;

        $bodies = [];
        foreach (FieldReader::links($entity, $resources) as $i => $link) {
            $format = $formats[$i] ?? null;
            [$uri, $fragment] = $format === null ? self::splitMediaFragment($link['uri']) : [$link['uri'], null];
            $canvas = $this->ids->parseCanvas($uri);
            $label = [LanguageMap::NONE => $this->config->hasResourceTitle() ? $link['title'] : null];
            foreach ($names as $language => $values) {
                $label[$language] = isset($values[$i]) ? (string) $values[$i] : null;
            }
            $label = LanguageMap::from($label);
            // A canvas of this site's has a known manifest; another site's canvas needs one stored.
            $manifest = $canvas !== null ? $this->ids->manifest($canvas['item']) : (isset($manifests[$i]) ? (string) $manifests[$i] : null);
            $source = $format !== null ? Text::create($uri, (string) $format) : ($manifest === null ? $uri : Reference::canvas($uri, $manifest));
            $body = SpecificResource::create($source)
                ->setPurpose($purpose)
                ->setLabel($label->isEmpty() ? null : $label);
            if ($fragment !== null) {
                $body->setSelector(FragmentSelector::fromValue($fragment));
            }
            $generator = $generators[$i] ?? null;
            $bodies[] = $body->setGenerator($generator === null ? null : Software::create((string) $generator));
        }

        return $bodies;
    }

    /**
     * The whole item ({id, type: Manifest}), a canvas ({id, type: Canvas, partOf}), or part of a
     * canvas (a SpecificResource with a selector).
     *
     * @param array<string, mixed> $entity
     */
    private function target(array $entity, string $item): SpecificResource|Reference
    {
        $config = $this->config;
        $key = self::first($entity, $config->getTargetCanvas());
        $uri = self::first($entity, $config->getTargetUri());
        $manifest = self::first($entity, $config->getTargetManifest());
        if ($key === null && $uri === null) {
            return Reference::create($manifest ?? $this->ids->manifest($item), 'Manifest');
        }

        $canvas = $key !== null
            ? Reference::canvas($this->ids->canvas($item, $key), $this->ids->manifest($item))
            : Reference::canvas((string) $uri, $manifest);

        $type = self::first($entity, $config->getSelectorType());
        $value = self::first($entity, $config->getSelectorValue());
        if ($value === null || ($type === null && $config->getSelectorType() !== null)) {
            return $canvas;
        }

        return SpecificResource::create($canvas)->setSelector(self::selector($type, $value));
    }

    /**
     * @param array<string, mixed> $entity
     *
     * @return array{0: string, 1: string} the group key and the page name
     */
    private function canvasGroup(array $entity, string $item): array
    {
        $key = self::first($entity, $this->config->getTargetCanvas());
        if ($key !== null) {
            return [$this->ids->canvas($item, $key), $key];
        }
        $uri = self::first($entity, $this->config->getTargetUri());
        $manifest = self::first($entity, $this->config->getTargetManifest());

        return $uri !== null ? [$uri, 'external'] : [$manifest ?? $this->ids->manifest($item), 'manifest'];
    }

    /**
     * @param string|null $type "fragment", "svg", "point" or "image-api"; null to work it out from the value
     */
    private static function selector(?string $type, string $value): Selector
    {
        $type ??= match (true) {
            str_starts_with(ltrim($value), '<') => 'svg',
            str_starts_with(ltrim($value), '{') => 'image-api',
            preg_match(self::POINT_PATTERN, $value) === 1 => 'point',
            default => 'fragment',
        };

        return match ($type) {
            'fragment' => FragmentSelector::fromValue($value),
            'svg' => SvgSelector::create($value),
            'point' => self::point($value),
            'image-api' => self::imageApi($value),
            default => throw new InvalidArgumentException(sprintf('Unknown selector type "%s"; use fragment, svg, point or image-api', $type)),
        };
    }

    private static function imageApi(string $value): ImageApiSelector
    {
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('An image-api selector must be a JSON object', previous: $e);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('An image-api selector must be a JSON object');
        }
        $allowed = ['region', 'size', 'rotation', 'quality', 'format'];
        $params = [];
        foreach ($decoded as $key => $param) {
            if (!in_array($key, $allowed, true) || !is_string($param) || $param === '') {
                throw new InvalidArgumentException(sprintf('Invalid image-api selector parameter "%s"', (string) $key));
            }
            $params[$key] = $param;
        }

        return ImageApiSelector::create(
            $params['region'] ?? null,
            $params['size'] ?? null,
            $params['rotation'] ?? null,
            $params['quality'] ?? null,
            $params['format'] ?? null,
        );
    }

    private static function point(string $value): PointSelector
    {
        if (preg_match(self::POINT_PATTERN, $value, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new InvalidArgumentException(sprintf('A point selector must be "x,y", "x,y,t" or ",,t", "%s" given', $value));
        }
        $time = $parts[3] ?? $parts[4] ?? null;

        return PointSelector::create(
            $parts[1] === null ? null : (int) $parts[1],
            $parts[2] === null ? null : (int) $parts[2],
            $time === null ? null : (float) $time,
        );
    }

    /**
     * "…/canvas/m88#t=312,348" → ["…/canvas/m88", "t=312,348"]. Fragments that aren't media
     * fragments (e.g. "#section-2") stay on the URI.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function splitMediaFragment(string $uri): array
    {
        $hash = strpos($uri, '#');
        if ($hash === false) {
            return [$uri, null];
        }
        $fragment = substr($uri, $hash + 1);

        return preg_match('/^(t|xywh)=/', $fragment) === 1 ? [substr($uri, 0, $hash), $fragment] : [$uri, null];
    }

    /**
     * @param array<string, mixed> $entity
     * @param LanguageSpec $specs
     */
    private function languageMap(array $entity, array $specs): LanguageMap
    {
        $values = [];
        foreach ($specs as $language => $spec) {
            $values[$language] = array_map(strval(...), FieldReader::values($entity, $spec));
        }

        return LanguageMap::from($values);
    }

    /**
     * @param array<string, mixed> $entity
     * @param LanguageSpec $specs
     *
     * @return list<Violation>
     */
    private function checkLanguages(array $entity, array $specs, string $use, string $what, string $motivation): array
    {
        $violations = [];
        $total = 0;
        foreach ($specs as $language => $spec) {
            $count = count(FieldReader::values($entity, $spec));
            $total += $count;
            if ($use === AnnotationMappingConfig::UNUSED) {
                if ($count > 0) {
                    $violations[] = Violation::warning(self::name($spec), sprintf('%s annotations do not use %s, so this is left out', ucfirst($motivation), $what), 'mapping-unused');
                }
            } elseif ($count > 1 && in_array($use, [AnnotationMappingConfig::OPTIONAL_ONE, AnnotationMappingConfig::REQUIRED_ONE], true)) {
                $violations[] = Violation::error(self::name($spec), sprintf('A %s annotation has at most one %s per language, %d given', $motivation, $what, $count), 'mapping-count');
            }
        }
        if ($total === 0 && in_array($use, [AnnotationMappingConfig::REQUIRED_ONE, AnnotationMappingConfig::REQUIRED_MANY], true)) {
            $names = implode(', ', array_map(self::name(...), array_values($specs)));
            $violations[] = Violation::error($names, sprintf('A %s annotation needs %s in at least one language', $motivation, $what), 'mapping-required');
        }

        return $violations;
    }

    /**
     * @return list<Violation>
     */
    private static function checkCount(int $count, string $use, string $field, string $what, string $motivation): array
    {
        return match (true) {
            $use === AnnotationMappingConfig::UNUSED && $count > 0 => [Violation::warning($field, sprintf('%s annotations do not use a %s, so this is left out', ucfirst($motivation), $what), 'mapping-unused')],
            $count === 0 && in_array($use, [AnnotationMappingConfig::REQUIRED_ONE, AnnotationMappingConfig::REQUIRED_MANY], true) => [Violation::error($field, sprintf('A %s annotation needs a %s', $motivation, $what), 'mapping-required')],
            $count > 1 && in_array($use, [AnnotationMappingConfig::OPTIONAL_ONE, AnnotationMappingConfig::REQUIRED_ONE], true) => [Violation::error($field, sprintf('A %s annotation has one %s, %d given; save one annotation per %s', $motivation, $what, $count, $what), 'mapping-count')],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $entity
     * @param FieldSpec|null $spec
     *
     * @return list<string|int|float|bool>
     */
    private static function read(array $entity, string|\Closure|null $spec): array
    {
        return $spec === null ? [] : FieldReader::values($entity, $spec);
    }

    /**
     * @param array<string, mixed> $entity
     * @param FieldSpec|null $spec
     *
     * @return list<string|int|float|bool|null>
     */
    private static function aligned(array $entity, string|\Closure|null $spec): array
    {
        return $spec === null ? [] : FieldReader::aligned($entity, $spec);
    }

    /**
     * @param array<string, mixed> $entity
     * @param FieldSpec|null $spec
     */
    private static function first(array $entity, string|\Closure|null $spec): ?string
    {
        return $spec === null ? null : FieldReader::string($entity, $spec);
    }

    /**
     * @param FieldSpec|null $spec
     */
    private static function name(string|\Closure|null $spec): string
    {
        return $spec === null ? '(not configured)' : FieldReader::name($spec);
    }

    /**
     * A Unix timestamp (as Drupal stores it) or any date string PHP can read.
     *
     * @param array<string, mixed> $entity
     * @param FieldSpec|null $spec
     */
    private static function date(array $entity, string|\Closure|null $spec): ?\DateTimeImmutable
    {
        $value = self::read($entity, $spec)[0] ?? null;
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        if (preg_match('/^-?\d+$/', $value) === 1) {
            return new \DateTimeImmutable('@' . $value);
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $e) {
            throw new InvalidArgumentException(sprintf('Cannot read "%s" as a date', $value), previous: $e);
        }
    }
}
