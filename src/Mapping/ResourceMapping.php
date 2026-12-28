<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;
use Pcw\Iiif\Presentation\Exception\MappingException;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResult;
use Pcw\Iiif\Presentation\Mapping\Resolver\RightsResult;
use Pcw\Iiif\Presentation\Mapping\Resolver\TermResolver;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\UnsizedImage;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;
use Pcw\Iiif\Presentation\Value\RequiredStatement;

/**
 * @internal Shared field handling for manifests, collections and member references.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 * @phpstan-import-type FieldSpec from FieldReader
 * @phpstan-import-type LanguageSpec from MappingConfig
 * @phpstan-type Entity array<string, mixed>
 * @phpstan-type Translations array<string, Entity>
 */
final class ResourceMapping
{
    private readonly HtmlSanitizer $html;
    /** @var list<Violation> */
    private array $issues = [];

    public function __construct(
        private readonly MappingConfig $config,
        private readonly ?MediaResolver $media,
        private readonly ?TermResolver $terms,
    ) {
        $this->html = new HtmlSanitizer();
    }

    public function resetIssues(): void
    {
        $this->issues = [];
    }

    /** @return list<Violation> */
    public function issues(): array
    {
        return $this->issues;
    }

    public function addIssue(Violation $issue): void
    {
        $this->issues[] = $issue;
    }

    /**
     * Validates a langcode => entity translation map and returns the primary translation.
     *
     * @param Translations $translations
     *
     * @return Entity
     */
    public function primaryTranslation(array $translations): array
    {
        if ($translations === []) {
            throw new MappingException('At least one entity translation is required');
        }
        foreach (array_keys($translations) as $language) {
            LanguageMap::assertLanguage($language);
        }
        $primary = $this->config->language() ?? array_key_first($translations);

        return $translations[$primary] ?? reset($translations);
    }

    /** @param Entity $entity */
    public function itemId(array $entity): string
    {
        $spec = $this->config->fields()['itemId'];
        $value = FieldReader::string($entity, $spec, 'value', 'target_id');
        if ($value === null || trim($value) === '') {
            throw new MappingException(sprintf('Missing item ID in "%s"', FieldReader::name($spec)));
        }

        return $value;
    }

    /** @param Entity $entity */
    public function externalManifestUri(array $entity): ?string
    {
        $field = $this->config->fields()['externalManifest'] ?? null;
        $uri = $field === null ? '' : trim(FieldReader::string($entity, $field, 'uri', 'value') ?? '');

        return $uri === '' ? null : $uri;
    }

    /**
     * @param Entity $entity
     * @param Translations $translations
     */
    public function describe(
        Manifest|Collection $resource,
        array $entity,
        array $translations = [],
        ?RightsResult $rights = null,
    ): void {
        $this->describeReference($resource, $entity, $translations);
        if ($resource->getLabel() === null) {
            $spec = $this->config->fields()['label'] ?? null;
            $fields = is_array($spec) ? array_values($spec) : ($spec === null ? [] : [$spec]);
            $names = array_map(FieldReader::name(...), $fields);
            throw new MappingException($resource->getType() . ' has no label' . ($names === [] ? '. Configure label().' : ' in ' . implode(', ', $names)));
        }

        $summary = $this->config->summaryMapping();
        if ($summary !== null) {
            $value = $this->text($entity, $summary['field'], $translations, $summary['html'] ? $this->html->sanitize(...) : null);
            if (!$value->isEmpty()) {
                $resource->setSummary($value);
            }
        }
        foreach ($this->config->metadataMappings() as $mapping) {
            $value = $mapping['terms']
                ? $this->termLabels($entity, $mapping['field'])
                : $this->text($entity, $mapping['field'], $translations, $mapping['html'] ? $this->html->sanitize(...) : null, $mapping['translatable']);
            if (!$value->isEmpty()) {
                $resource->addMetadata(MetadataEntry::create($mapping['label'], $value));
            }
        }

        // Credit lines and licence statements may be plain text or HTML: each stays what it is.
        $statement = $this->config->statementMapping();
        $credit = $statement === null
            ? LanguageMap::empty()
            : $this->text($entity, $statement['value'], $translations, $this->html->sanitizeIfMarkup(...), $statement['translatable']);
        $licence = $rights?->getStatement()?->map($this->html->sanitizeIfMarkup(...));
        if (!$credit->isEmpty() || ($licence !== null && !$licence->isEmpty())) {
            $required = RequiredStatement::create($statement['label'] ?? 'Attribution', $credit);
            if ($licence !== null) {
                // A plain credit joined to an HTML licence must become HTML as a whole (wrapped in
                // <span>), or viewers would show the licence's tags as text.
                $joined = $required->appendValue($licence)->getValue();
                $required = RequiredStatement::create(
                    $required->getLabel(),
                    $joined->map(fn (string $v): string => $this->html->hasMarkup($v) ? $this->html->sanitize($v) : $v),
                );
            }
            $resource->setRequiredStatement($required);
        }
        $resource->setRights($rights?->getRights());
        $this->links($resource, $entity);
    }

    /**
     * @param Entity $entity
     * @param Translations $translations
     */
    public function describeReference(Manifest|Collection|ManifestReference $resource, array $entity, array $translations = []): void
    {
        $fields = $this->config->fields();
        if (isset($fields['label'])) {
            $label = $this->text($entity, $fields['label'], $translations);
            if (!$label->isEmpty()) {
                $resource->setLabel($label);
            }
        }
        $date = $fields['navDate'] ?? null;
        if ($date instanceof \Closure) {
            $value = $date($entity);
            $resource->setNavDate($value instanceof NavDate ? $value : IsoDate::toNavDate(is_string($value) ? $value : null));
        } elseif ($date !== null) {
            $resource->setNavDate(IsoDate::toNavDate(FieldReader::string($entity, $date)));
        }
        $place = $fields['navPlace'] ?? null;
        if ($place instanceof \Closure) {
            $value = $place($entity);
            $resource->setNavPlace($value instanceof NavPlace ? $value : GeoPoint::fromField(['place' => $value], 'place'));
        } elseif ($place !== null) {
            $resource->setNavPlace(GeoPoint::fromField($entity, $place));
        }
        $thumbnail = $this->image($entity, $fields['thumbnail'] ?? null);
        if ($thumbnail !== null) {
            $resource->addThumbnail($thumbnail);
        }
    }

    /**
     * @param Entity $entity
     * @param FieldSpec|null $field
     */
    public function image(array $entity, string|\Closure|null $field): Image|UnsizedImage|null
    {
        if ($field === null) {
            return null;
        }
        foreach ($this->resolveMedia($entity, $field) as $path => $result) {
            if ($result->content instanceof Image || $result->content instanceof UnsizedImage) {
                return $result->content;
            }
            if ($result->thumbnail !== null) {
                return $result->thumbnail;
            }
            throw new MappingException($path . ' did not resolve to an image or thumbnail');
        }

        return null;
    }

    /**
     * @param Entity $entity
     * @param FieldSpec $field
     *
     * @return iterable<string, MediaResult>
     */
    public function resolveMedia(array $entity, string|\Closure $field): iterable
    {
        foreach ($this->resolveReferences($entity, $field) as $path => ['media' => $result]) {
            yield $path => $result;
        }
    }

    /**
     * As resolveMedia(), with the field reference each result came from.
     *
     * @param Entity $entity
     * @param FieldSpec $field
     *
     * @return iterable<string, array{reference: array<string, mixed>, media: MediaResult}>
     */
    public function resolveReferences(array $entity, string|\Closure $field): iterable
    {
        $name = FieldReader::name($field);
        foreach (FieldReader::references($entity, $field) as $index => $reference) {
            $path = sprintf('%s[%d]', $name, $index);
            if ($this->media === null) {
                throw new MappingException($path . ' needs a MediaResolver');
            }
            try {
                $result = $this->media->resolve($name, $reference);
            } catch (IncompleteResourceException $e) {
                if ($this->config->incompleteMediaPolicy() === IncompleteMedia::Throw) {
                    throw $e;
                }
                $this->issues[] = Violation::warning($path, "$path: " . $e->getMessage() . ' (skipped)', 'mapping-media');
                continue;
            }
            if ($result !== null) {
                yield $path => ['reference' => $reference, 'media' => $result];
            }
        }
    }

    /**
     * @param Entity $entity
     * @param LanguageSpec $field
     * @param Translations $translations
     * @param (callable(string): string)|null $transform plain text when null
     * @param bool $translatable false: read once from $entity and write as `none` (see MappingConfig::metadata())
     */
    private function text(array $entity, string|array|\Closure $field, array $translations, ?callable $transform = null, bool $translatable = true): LanguageMap
    {
        $transform ??= $this->html->toPlainText(...);
        $default = $this->config->language();
        if (!$translatable && !is_array($field)) {
            return LanguageFields::read($entity, $field, LanguageMap::NONE, $transform);
        }
        if (is_string($field) && $translations !== []) {
            $values = LanguageFields::fromTranslations($translations, $field, $transform);
            $languages = array_keys($translations);
        } else {
            $values = LanguageFields::read($entity, $field, $default, $transform);
            $languages = is_array($field) ? array_keys($field) : [];
        }
        if ($this->config->missingLanguagePolicy() === MissingLanguage::FallbackToNone
            && !$values->has(LanguageMap::NONE) && array_diff($languages, $values->languages()) !== []) {
            $fallback = $default === null ? [] : $values->get($default);
            $first = $values->languages()[0] ?? LanguageMap::NONE;
            $fallback = $fallback === [] ? $values->get($first) : $fallback;
            $values = $values->with(LanguageMap::NONE, $fallback);
        }

        return $values;
    }

    /**
     * @param Entity $entity
     * @param LanguageSpec $field
     */
    private function termLabels(array $entity, string|array|\Closure $field): LanguageMap
    {
        if (is_array($field)) {
            throw new \LogicException('Taxonomy metadata needs a reference field');
        }
        $value = LanguageMap::empty();
        foreach (FieldReader::references($entity, $field) as $reference) {
            if ($this->terms === null) {
                throw new MappingException(sprintf('"%s" needs a TermResolver', FieldReader::name($field)));
            }
            $label = $this->terms->label($reference);
            if ($label !== null) {
                $value = $value->merge($label);
            }
        }

        return $value->map($this->html->toPlainText(...));
    }

    /** @param Entity $entity */
    private function links(Manifest|Collection $resource, array $entity): void
    {
        foreach ($this->config->linkMappings() as $kind => $read) {
            $links = $read($entity) ?? [];
            if (!is_iterable($links)) {
                throw new MappingException("$kind() callback must return an iterable of links");
            }
            foreach ($links as $link) {
                $link = is_string($link) && $kind === 'homepage' ? ['id' => $link] : $link;
                if (!is_array($link) || !is_string($link['id'] ?? null) || trim($link['id']) === '') {
                    continue;
                }
                $url = trim($link['id']);
                /** @var \Pcw\Iiif\Presentation\Value\LanguageMap|string|array<string, list<string|null>|string|null>|null $label */
                $label = ($link['label'] ?? null) instanceof LanguageMap || is_string($link['label'] ?? null) || is_array($link['label'] ?? null)
                    ? $link['label']
                    : null;
                $language = is_string($link['language'] ?? null) ? $link['language'] : null;
                $format = is_string($link['format'] ?? null) ? $link['format'] : null;
                $profile = is_string($link['profile'] ?? null) ? $link['profile'] : null;
                $type = is_string($link['type'] ?? null) ? $link['type'] : null;
                match ($kind) {
                    'homepage' => $resource->addHomepage($url, $label, $language, $format ?? 'text/html'),
                    'seeAlso' => $resource->addSeeAlso($url, $format, $profile, $label, $type, $language),
                    'rendering' => $resource->addRendering($url, $label ?? $url, $format ?? 'application/octet-stream', $type ?? 'Text', $language, $profile),
                };
            }
        }
    }
}
