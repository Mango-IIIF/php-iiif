<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * Describes how an annotation entity is stored: which field holds the motivation, the target, the
 * text bodies, the linked resources and so on. Every method takes a field spec (a field name or a
 * Closure given the entity); the per-language ones take [language => spec], or one spec for text
 * with no language.
 *
 * Which fields a motivation uses is set by its rule (see DEFAULT_RULES and rule()). The mapper
 * writes only those fields, and AnnotationMapper::check() reports anything else that is filled.
 *
 * @phpstan-import-type FieldSpec from FieldReader
 *
 * @phpstan-type LanguageSpec array<string, FieldSpec>
 * @phpstan-type MotivationRule array{label: string, body: string, resources: string}
 */
final class AnnotationMappingConfig
{
    /** Not used: any value is reported and left out. */
    /** The text format when none is given. */
    public const DEFAULT_FORMAT = 'text/plain';

    public const UNUSED = '-';
    /** Optional, at most one value per language (or one resource). */
    public const OPTIONAL_ONE = '0..1';
    /** Optional, any number of values. */
    public const OPTIONAL_MANY = '0..n';
    /** Required, exactly one value per language (or one resource). */
    public const REQUIRED_ONE = '1';
    /** Required, one or more values. */
    public const REQUIRED_MANY = '1..n';

    /**
     * One annotation, one motivation: what each one may hold. "label" is the annotation's label,
     * "body" the text fields (with their generators), "resources" the linked URIs (with theirs).
     * Text is one value per language for every motivation: a tag is one annotation, so several
     * tags on the same part are several annotations (as in IIIF Cookbook recipe 0021). A tag may
     * also link the entity it stands for (recipe 0258), and a link may say what it links to
     * (recipe 0022). Motivations not listed may use everything.
     *
     * @var array<string, MotivationRule>
     */
    public const DEFAULT_RULES = [
        'commenting' => ['label' => self::OPTIONAL_ONE, 'body' => self::REQUIRED_ONE, 'resources' => self::UNUSED],
        'supplementing' => ['label' => self::UNUSED, 'body' => self::REQUIRED_ONE, 'resources' => self::UNUSED],
        'tagging' => ['label' => self::UNUSED, 'body' => self::REQUIRED_ONE, 'resources' => self::OPTIONAL_ONE],
        'identifying' => ['label' => self::UNUSED, 'body' => self::UNUSED, 'resources' => self::REQUIRED_MANY],
        'highlighting' => ['label' => self::UNUSED, 'body' => self::OPTIONAL_ONE, 'resources' => self::UNUSED],
        'linking' => ['label' => self::UNUSED, 'body' => self::OPTIONAL_ONE, 'resources' => self::REQUIRED_ONE],
    ];

    /** @var MotivationRule */
    private const OPEN_RULE = ['label' => self::OPTIONAL_MANY, 'body' => self::OPTIONAL_MANY, 'resources' => self::OPTIONAL_MANY];

    /** @var FieldSpec|null */
    private string|\Closure|null $item = null;
    /** @var FieldSpec */
    private string|\Closure $key = 'nid';
    /** @var FieldSpec|null */
    private string|\Closure|null $motivation = null;
    private ?Motivation $defaultMotivation = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $targetCanvas = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $targetUri = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $targetManifest = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $selectorType = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $selectorValue = null;
    /** @var LanguageSpec */
    private array $label = [];
    /** @var LanguageSpec */
    private array $body = [];
    /** @var FieldSpec|null */
    private string|\Closure|null $bodyPurpose = null;
    private string $format = self::DEFAULT_FORMAT;
    private bool $textChoice = false;
    /** @var LanguageSpec */
    private array $generator = [];
    /** @var FieldSpec|null */
    private string|\Closure|null $annotationGenerator = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $classification = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $resources = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $resourceGenerator = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $resourceManifest = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $resourceFormat = null;
    /** @var LanguageSpec */
    private array $resourceLabel = [];
    private bool $resourceTitle = true;
    /** @var FieldSpec|null */
    private string|\Closure|null $creator = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $creatorName = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $created = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $modified = null;
    /** @var FieldSpec|null */
    private string|\Closure|null $status = null;
    /** @var array<array-key, string> */
    private array $statusMap = [];
    /** @var array<string, MotivationRule> */
    private array $rules = self::DEFAULT_RULES;

    public static function create(): self
    {
        return new self();
    }

    /**
     * The annotated item (e.g. an entity reference); it gives {item} in the IDs.
     *
     * @param FieldSpec $spec
     */
    public function item(string|\Closure $spec): self
    {
        $this->item = $spec;

        return $this;
    }

    /**
     * The annotation's own key, {key} in its ID. Defaults to "nid".
     *
     * @param FieldSpec $spec
     */
    public function key(string|\Closure $spec): self
    {
        $this->key = $spec;

        return $this;
    }

    /**
     * @param FieldSpec $spec a field holding e.g. "commenting"
     */
    public function motivation(string|\Closure $spec): self
    {
        $this->motivation = $spec;

        return $this;
    }

    /**
     * Used when there is no motivation field, or it is empty.
     */
    public function defaultMotivation(?Motivation $motivation): self
    {
        $this->defaultMotivation = $motivation;

        return $this;
    }

    /**
     * The key of a canvas in the item's own manifest. Leave it and targetUri() empty for an
     * annotation about the whole item.
     *
     * @param FieldSpec $spec
     */
    public function targetCanvas(string|\Closure $spec): self
    {
        $this->targetCanvas = $spec;

        return $this;
    }

    /**
     * The full URI of a canvas in another (external) manifest, instead of targetCanvas().
     *
     * @param FieldSpec $spec
     */
    public function targetUri(string|\Closure $spec): self
    {
        $this->targetUri = $spec;

        return $this;
    }

    /**
     * An external Manifest URI. With a targetUri() canvas it is written as its `partOf`.
     * With neither a canvas key nor a canvas URI, it is the target itself.
     *
     * @param FieldSpec $spec
     */
    public function targetManifest(string|\Closure $spec): self
    {
        $this->targetManifest = $spec;

        return $this;
    }

    /**
     * The part of the canvas: "xywh=…" or "t=…" (a fragment), "<svg…>" (an SVG shape),
     * or "x,y", "x,y,t" or ",,t" (a point).
     *
     * With no $type field, the type is worked out from the value. A $type field holds "fragment",
     * "svg" or "point", for sites that store the two separately.
     *
     * @param FieldSpec $value
     * @param FieldSpec|null $type
     */
    public function selector(string|\Closure $value, string|\Closure|null $type = null): self
    {
        $this->selectorValue = $value;
        $this->selectorType = $type;

        return $this;
    }

    /**
     * The annotation's label, e.g. a note's title.
     *
     * @param FieldSpec|LanguageSpec $spec
     */
    public function label(string|\Closure|array $spec): self
    {
        $this->label = self::languages($spec);

        return $this;
    }

    /**
     * Text bodies, one TextualBody per value; a tagging annotation's text is its tag.
     *
     * @param FieldSpec|LanguageSpec $spec
     * @param string $format a media type such as "text/plain", or the name of a field holding one.
     *        AnnotationParser always fills a format field, with DEFAULT_FORMAT when there is no text,
     *        so it can be a required field.
     */
    public function body(string|\Closure|array $spec, string $format = self::DEFAULT_FORMAT): self
    {
        $this->body = self::languages($spec);
        $this->format = $format;

        return $this;
    }

    /**
     * Writes text in more than one language as a single Choice of TextualBodies, so viewers show
     * one language (IIIF Cookbook recipe 0346), rather than one body per language. Text in one
     * language is always a plain body. AnnotationParser accepts both forms.
     */
    public function textChoice(bool $choice = true): self
    {
        $this->textChoice = $choice;

        return $this;
    }

    public function isTextChoice(): bool
    {
        return $this->textChoice;
    }

    /**
     * The software (e.g. AI model) that wrote the text bodies; empty means a person did. One field
     * applies to the text in every language; [lang => field] records each language separately.
     *
     * @param FieldSpec|LanguageSpec $spec
     */
    public function generator(string|\Closure|array $spec): self
    {
        $this->generator = self::languages($spec);

        return $this;
    }

    /**
     * Linked resources: the entities of an identifying annotation, or the target of a link. A media
     * fragment on the uri ("#t=…") becomes a FragmentSelector.
     *
     * With $title (a link field, items uri + title), the title is a language-neutral name, written
     * as `label: {none: […]}`. Without it (a plain URI field, items [value => uri]), names are kept
     * only in resourceLabel() fields, and a language-neutral name is saved in each of them.
     *
     * @param FieldSpec $spec
     */
    public function resources(string|\Closure $spec, bool $title = true): self
    {
        if ($title && FieldReader::property($spec) !== null) {
            throw new InvalidArgumentException(sprintf('"%s" is one property of a field, so it has no link title: use resources(…, title: false) and resourceLabel()', FieldReader::name($spec)));
        }
        $this->resources = $spec;
        $this->resourceTitle = $title;

        return $this;
    }

    /**
     * The software that suggested each resource, lined up with resources(); empty means a person did.
     *
     * @param FieldSpec $spec
     */
    public function resourceGenerator(string|\Closure $spec): self
    {
        $this->resourceGenerator = $spec;

        return $this;
    }

    /**
     * The manifest each resource is a canvas of, lined up with resources(), for links to canvases in
     * other sites' manifests: the resource is written as a Canvas with this `partOf`, so a viewer
     * knows what to open. Canvases with this site's own IDs need no value; their manifest is worked
     * out from the ID.
     *
     * @param FieldSpec $spec
     */
    public function resourceManifest(string|\Closure $spec): self
    {
        $this->resourceManifest = $spec;

        return $this;
    }

    /**
     * Each resource's name in particular languages, lined up with resources(), e.g.
     * ['en' => 'field_resource_title_en', 'cy' => 'field_resource_title_cy'] for Cardiff / Caerdydd.
     * They are added to the resource's label next to the language-neutral title.
     *
     * @param LanguageSpec $specs
     */
    public function resourceLabel(array $specs): self
    {
        if (isset($specs[LanguageMap::NONE])) {
            throw new InvalidArgumentException('A resource\'s language-neutral name is its link title; resourceLabel() is for named languages');
        }
        $this->resourceLabel = self::languages($specs);

        return $this;
    }

    /**
     * @param FieldSpec $spec the creator's URI
     * @param FieldSpec|null $name the creator's display name
     */
    public function creator(string|\Closure $spec, string|\Closure|null $name = null): self
    {
        $this->creator = $spec;
        $this->creatorName = $name;

        return $this;
    }

    /**
     * @param FieldSpec $spec the name of the software that generated the annotation as a whole
     */
    public function annotationGenerator(string|\Closure $spec): self
    {
        $this->annotationGenerator = $spec;

        return $this;
    }

    /**
     * @param FieldSpec $spec an explicit purpose shared by the main text bodies
     */
    public function bodyPurpose(string|\Closure $spec): self
    {
        $this->bodyPurpose = $spec;

        return $this;
    }

    /**
     * @param FieldSpec $spec plain, language-neutral classification text in a separate body
     */
    public function classification(string|\Closure $spec): self
    {
        $this->classification = $spec;

        return $this;
    }

    /**
     * @param FieldSpec $spec media types of linked Text resources, aligned with resources()
     */
    public function resourceFormat(string|\Closure $spec): self
    {
        $this->resourceFormat = $spec;

        return $this;
    }

    /**
     * @param FieldSpec $spec a Unix timestamp or a date string
     */
    public function created(string|\Closure $spec): self
    {
        $this->created = $spec;

        return $this;
    }

    /**
     * Left out of the annotation when it equals created().
     *
     * @param FieldSpec $spec a Unix timestamp or a date string
     */
    public function modified(string|\Closure $spec): self
    {
        $this->modified = $spec;

        return $this;
    }

    /**
     * The annotation's moderation state, written as `schema:creativeWorkStatus`. Values missing
     * from $map (such as "published") are left out.
     *
     * @param FieldSpec $spec
     * @param array<array-key, string> $map stored state => written status, e.g. ['pending' => 'Draft', 'rejected' => 'Rejected']
     */
    public function status(string|\Closure $spec, array $map): self
    {
        $this->status = $spec;
        $this->statusMap = $map;

        return $this;
    }

    /**
     * Sets which fields a motivation may use, replacing its default rule.
     *
     * Each of $label, $body and $resources is one of UNUSED, OPTIONAL_ONE, OPTIONAL_MANY,
     * REQUIRED_ONE or REQUIRED_MANY.
     */
    public function rule(Motivation|string $motivation, string $label, string $body, string $resources): self
    {
        foreach (['label' => $label, 'body' => $body, 'resources' => $resources] as $slot => $use) {
            if (!in_array($use, [self::UNUSED, self::OPTIONAL_ONE, self::OPTIONAL_MANY, self::REQUIRED_ONE, self::REQUIRED_MANY], true)) {
                throw new InvalidArgumentException(sprintf('Unknown %s rule "%s"', $slot, $use));
            }
        }
        $this->rules[$motivation instanceof Motivation ? $motivation->value : $motivation] = ['label' => $label, 'body' => $body, 'resources' => $resources];

        return $this;
    }

    /**
     * @return MotivationRule
     */
    public function getRule(string $motivation): array
    {
        return $this->rules[$motivation] ?? self::OPEN_RULE;
    }

    /** @return FieldSpec|null */
    public function getItem(): string|\Closure|null
    {
        return $this->item;
    }

    /** @return FieldSpec */
    public function getKey(): string|\Closure
    {
        return $this->key;
    }

    /** @return FieldSpec|null */
    public function getMotivation(): string|\Closure|null
    {
        return $this->motivation;
    }

    public function getDefaultMotivation(): ?Motivation
    {
        return $this->defaultMotivation;
    }

    /** @return FieldSpec|null */
    public function getTargetCanvas(): string|\Closure|null
    {
        return $this->targetCanvas;
    }

    /** @return FieldSpec|null */
    public function getTargetUri(): string|\Closure|null
    {
        return $this->targetUri;
    }

    /** @return FieldSpec|null */
    public function getTargetManifest(): string|\Closure|null
    {
        return $this->targetManifest;
    }

    /** @return FieldSpec|null */
    public function getSelectorType(): string|\Closure|null
    {
        return $this->selectorType;
    }

    /** @return FieldSpec|null */
    public function getSelectorValue(): string|\Closure|null
    {
        return $this->selectorValue;
    }

    /** @return LanguageSpec */
    public function getLabel(): array
    {
        return $this->label;
    }

    /** @return LanguageSpec */
    public function getBody(): array
    {
        return $this->body;
    }

    /**
     * A media type, or the name of the field holding one (see isFormatField()).
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    public function isFormatField(): bool
    {
        return !str_contains($this->format, '/');
    }

    /** @return LanguageSpec */
    public function getGenerator(): array
    {
        return $this->generator;
    }

    /** @return FieldSpec|null */
    public function getResources(): string|\Closure|null
    {
        return $this->resources;
    }

    /** @return FieldSpec|null */
    public function getResourceGenerator(): string|\Closure|null
    {
        return $this->resourceGenerator;
    }

    /** @return FieldSpec|null */
    public function getResourceManifest(): string|\Closure|null
    {
        return $this->resourceManifest;
    }

    /** @return LanguageSpec */
    public function getResourceLabel(): array
    {
        return $this->resourceLabel;
    }

    /**
     * Whether resources() is a link field whose title is the language-neutral name.
     */
    public function hasResourceTitle(): bool
    {
        return $this->resourceTitle;
    }

    /** @return FieldSpec|null */
    public function getCreator(): string|\Closure|null
    {
        return $this->creator;
    }

    /** @return FieldSpec|null */
    public function getCreatorName(): string|\Closure|null
    {
        return $this->creatorName;
    }

    /** @return FieldSpec|null */
    public function getAnnotationGenerator(): string|\Closure|null
    {
        return $this->annotationGenerator;
    }

    /** @return FieldSpec|null */
    public function getBodyPurpose(): string|\Closure|null
    {
        return $this->bodyPurpose;
    }

    /** @return FieldSpec|null */
    public function getClassification(): string|\Closure|null
    {
        return $this->classification;
    }

    /** @return FieldSpec|null */
    public function getResourceFormat(): string|\Closure|null
    {
        return $this->resourceFormat;
    }

    /** @return FieldSpec|null */
    public function getCreated(): string|\Closure|null
    {
        return $this->created;
    }

    /** @return FieldSpec|null */
    public function getModified(): string|\Closure|null
    {
        return $this->modified;
    }

    /** @return FieldSpec|null */
    public function getStatus(): string|\Closure|null
    {
        return $this->status;
    }

    /** @return array<array-key, string> */
    public function getStatusMap(): array
    {
        return $this->statusMap;
    }

    /**
     * @param FieldSpec|LanguageSpec $spec
     *
     * @return LanguageSpec
     */
    private static function languages(string|\Closure|array $spec): array
    {
        if (!is_array($spec)) {
            return [LanguageMap::NONE => $spec];
        }
        foreach (array_keys($spec) as $language) {
            if ($language !== LanguageMap::NONE) {
                LanguageMap::assertLanguage((string) $language);
            }
        }

        return $spec;
    }
}
