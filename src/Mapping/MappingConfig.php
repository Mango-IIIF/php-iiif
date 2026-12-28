<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * Site-specific field mappings shared by the manifest and collection mappers.
 *
 * @phpstan-import-type FieldSpec from FieldReader
 * @phpstan-import-type LanguageInput from LanguageMap
 * @phpstan-type LanguageSpec FieldSpec|array<string, FieldSpec>
 * @phpstan-type TextMapping array{field: LanguageSpec, html: bool}
 * @phpstan-type MetadataMapping array{field: LanguageSpec, label: LanguageMap, html: bool, terms: bool, translatable: bool}
 * @phpstan-type StatementMapping array{label: LanguageMap, value: LanguageSpec, translatable: bool}
 * @phpstan-type TranscriptMapping array{field: string, for: string, languageKey: string, downloads: bool}
 */
final class MappingConfig
{
    /** @var array{itemId: FieldSpec, label?: LanguageSpec, navDate?: FieldSpec, navPlace?: FieldSpec, thumbnail?: FieldSpec, coverImage?: string|null, externalManifest?: string|null, members?: string} */
    private array $fields = ['itemId' => 'nid'];
    private ?string $language = null;
    private MissingLanguage $missingLanguage = MissingLanguage::Omit;
    /** @var TextMapping|null */
    private ?array $summary = null;
    /** @var list<MetadataMapping> */
    private array $metadata = [];
    /** @var StatementMapping|null */
    private ?array $statement = null;
    /** @var list<TranscriptMapping> */
    private array $transcripts = [];
    /** @var array{homepage?: \Closure, seeAlso?: \Closure, rendering?: \Closure} */
    private array $links = [];
    /** @var list<string> */
    private array $canvases = [];
    /** @var list<array{field: string, paintWhenAlone: bool}> */
    private array $documents = [];
    private bool $audioPlaceholder = false;
    /** @var array{url: ?string, autocomplete: bool, autocompleteUrl: ?string}|null */
    private ?array $search = null;
    private IncompleteMedia $incompleteMedia = IncompleteMedia::Throw;
    private ?\Closure $extra = null;

    public static function create(): self
    {
        return new self();
    }

    /**
     * Keys are fluent method names. Repeated calls are lists, and options with several arguments
     * use named argument maps (e.g. ['field' => 'body', 'html' => true] for summary).
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $mapping = self::create();
        foreach ($config as $method => $value) {
            $calls = match ($method) {
                'metadata', 'termMetadata', 'canvases', 'documents', 'transcripts' => is_array($value) && array_is_list($value) ? $value : [$value],
                'defaultLanguage', 'missingLanguage', 'label', 'summary', 'requiredStatement', 'navDate',
                'navPlace', 'members', 'thumbnail', 'coverImage', 'coverImageAsPlaceholder',
                'externalManifest', 'search', 'itemId', 'incompleteMedia' => [$value],
                default => throw new InvalidArgumentException(sprintf('Unknown mapping setting "%s"', $method)),
            };
            foreach ($calls as $call) {
                if (is_string($call)) {
                    $call = match ($method) {
                        'missingLanguage' => MissingLanguage::from($call),
                        'incompleteMedia' => IncompleteMedia::from($call),
                        default => $call,
                    };
                }
                $named = is_array($call) && (in_array($method, ['metadata', 'termMetadata', 'requiredStatement', 'search', 'transcripts'], true)
                    || (in_array($method, ['summary', 'documents'], true) && array_key_exists('field', $call)));
                $args = $named ? $call : [$call];
                self::dispatch($mapping, $method, $args);
            }
        }

        return $mapping;
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private static function dispatch(self $mapping, string $method, array $args): void
    {
        /** @var callable $callable */
        $callable = [$mapping, $method];
        $callable(...$args);
    }

    public function defaultLanguage(?string $lang): self
    {
        if ($lang !== null) {
            LanguageMap::assertLanguage($lang);
        }
        $this->language = $lang;

        return $this;
    }

    public function missingLanguage(MissingLanguage $policy): self
    {
        $this->missingLanguage = $policy;

        return $this;
    }

    /** @param LanguageSpec $field */
    public function label(string|array|\Closure $field): self
    {
        $this->fields['label'] = $field;

        return $this;
    }

    /** @param LanguageSpec $field */
    public function summary(string|array|\Closure $field, bool $html = false): self
    {
        $this->summary = ['field' => $field, 'html' => $html];

        return $this;
    }

    /**
     * With translatable: false, the value is not translated (a name, a date, a credit line): it is
     * read once, from the primary entity, and written as language-neutral (`none`) instead of being
     * repeated under every translation's language. A callback's plain return value is written as
     * `none` too; a LanguageMap it returns, or a [lang => field] spec, is used as it is.
     *
     * @param LanguageSpec $field
     * @param LanguageInput $label
     */
    public function metadata(string|array|\Closure $field, LanguageMap|string|array $label, bool $html = false, bool $translatable = true): self
    {
        $this->metadata[] = ['field' => $field, 'label' => LanguageMap::coerce($label), 'html' => $html, 'terms' => false, 'translatable' => $translatable];

        return $this;
    }

    /** @param LanguageInput $label */
    public function termMetadata(string|\Closure $field, LanguageMap|string|array $label): self
    {
        $this->metadata[] = ['field' => $field, 'label' => LanguageMap::coerce($label), 'html' => false, 'terms' => true, 'translatable' => true];

        return $this;
    }

    /**
     * A value that contains markup is sanitised as HTML; plain text is written as plain text.
     * translatable: false works as for metadata().
     *
     * @param LanguageInput $label
     * @param LanguageSpec $value
     */
    public function requiredStatement(LanguageMap|string|array $label, string|array|\Closure $value, bool $translatable = true): self
    {
        $this->statement = ['label' => LanguageMap::coerce($label), 'value' => $value, 'translatable' => $translatable];

        return $this;
    }

    /**
     * Timed text (WebVTT captions or transcripts) for the recording mapped from $for: each
     * reference in $field is resolved by the MediaResolver, which returns a Text (or a Choice of
     * Texts), and they are added to the first audio or video Canvas from $for with
     * Canvas::addTranscript(), as one Choice when there are several.
     *
     * A file with no language of its own gets the reference's $languageKey value (e.g. a
     * `langcode` stored on each field item). With downloads: true, each file is also added to the
     * Canvas's `rendering`.
     */
    public function transcripts(string $field, string $for, string $languageKey = 'langcode', bool $downloads = false): self
    {
        $this->transcripts[] = ['field' => $field, 'for' => $for, 'languageKey' => $languageKey, 'downloads' => $downloads];

        return $this;
    }

    public function navDate(string|\Closure $field): self
    {
        $this->fields['navDate'] = $field;

        return $this;
    }

    public function navPlace(string|\Closure $field): self
    {
        $this->fields['navPlace'] = $field;

        return $this;
    }

    public function homepage(callable $fn): self
    {
        $this->links['homepage'] = \Closure::fromCallable($fn);

        return $this;
    }

    public function seeAlso(callable $fn): self
    {
        $this->links['seeAlso'] = \Closure::fromCallable($fn);

        return $this;
    }

    public function rendering(callable $fn): self
    {
        $this->links['rendering'] = \Closure::fromCallable($fn);

        return $this;
    }

    public function members(string $field): self
    {
        $this->fields['members'] = $field;

        return $this;
    }

    public function thumbnail(string|\Closure $field): self
    {
        $this->fields['thumbnail'] = $field;

        return $this;
    }

    public function canvases(string $field): self
    {
        $this->canvases[] = $field;

        return $this;
    }

    public function documents(string $field, bool $paintWhenAlone = false): self
    {
        $this->documents[] = ['field' => $field, 'paintWhenAlone' => $paintWhenAlone];

        return $this;
    }

    public function coverImage(?string $field): self
    {
        $this->fields['coverImage'] = $field;

        return $this;
    }

    public function coverImageAsPlaceholder(bool $also = false): self
    {
        $this->audioPlaceholder = $also;

        return $this;
    }

    public function externalManifest(?string $field): self
    {
        $this->fields['externalManifest'] = $field;

        return $this;
    }

    public function search(bool $enabled = true, ?string $url = null, bool $autocomplete = true, ?string $autocompleteUrl = null): self
    {
        $this->search = $enabled ? ['url' => $url, 'autocomplete' => $autocomplete, 'autocompleteUrl' => $autocompleteUrl] : null;

        return $this;
    }

    public function itemId(string|\Closure $field = 'nid'): self
    {
        $this->fields['itemId'] = $field;

        return $this;
    }

    public function incompleteMedia(IncompleteMedia $policy): self
    {
        $this->incompleteMedia = $policy;

        return $this;
    }

    public function extra(callable $fn): self
    {
        $this->extra = \Closure::fromCallable($fn);

        return $this;
    }

    /**
     * @internal
     * @return array{itemId: FieldSpec, label?: LanguageSpec, navDate?: FieldSpec, navPlace?: FieldSpec, thumbnail?: FieldSpec, coverImage?: string|null, externalManifest?: string|null, members?: string}
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /** @internal */
    public function language(): ?string
    {
        return $this->language;
    }

    /** @internal */
    public function missingLanguagePolicy(): MissingLanguage
    {
        return $this->missingLanguage;
    }

    /**
     * @internal
     * @return TextMapping|null
     */
    public function summaryMapping(): ?array
    {
        return $this->summary;
    }

    /**
     * @internal
     * @return list<MetadataMapping>
     */
    public function metadataMappings(): array
    {
        return $this->metadata;
    }

    /**
     * @internal
     * @return StatementMapping|null
     */
    public function statementMapping(): ?array
    {
        return $this->statement;
    }

    /**
     * @internal
     * @return list<TranscriptMapping>
     */
    public function transcriptMappings(): array
    {
        return $this->transcripts;
    }

    /**
     * @internal
     * @return array{homepage?: \Closure, seeAlso?: \Closure, rendering?: \Closure}
     */
    public function linkMappings(): array
    {
        return $this->links;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function canvasFields(): array
    {
        return $this->canvases;
    }

    /**
     * @internal
     * @return list<array{field: string, paintWhenAlone: bool}>
     */
    public function documentFields(): array
    {
        return $this->documents;
    }

    /** @internal */
    public function audioPlaceholder(): bool
    {
        return $this->audioPlaceholder;
    }

    /**
     * @internal
     * @return array{url: ?string, autocomplete: bool, autocompleteUrl: ?string}|null
     */
    public function searchSettings(): ?array
    {
        return $this->search;
    }

    /** @internal */
    public function incompleteMediaPolicy(): IncompleteMedia
    {
        return $this->incompleteMedia;
    }

    /** @internal */
    public function extraMapping(): ?\Closure
    {
        return $this->extra;
    }
}
