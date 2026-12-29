# pcw/iiif-presentation — API reference

Complete reference for all public classes, methods, validation rules, and parsers in `pcw/iiif-presentation`. Worked examples are in [USAGE.md](USAGE.md).

All classes live under `Pcw\Iiif\Presentation\`.

## Contents

1. [Conventions](#1-conventions)
2. [Common resource methods](#2-common-resource-methods)
3. [Resources](#3-resources): Collection, Manifest, Canvas, Range, AnnotationPage, AnnotationCollection, Annotation, ManifestReference, Agent
4. [Content resources](#4-content-resources): Image, Sound, Video, Text, Dataset, Model3d, Choice
5. [Services](#5-services)
6. [Annotation building blocks](#6-annotation-building-blocks): Motivation, TextualBody, SpecificResource, selectors
7. [Values](#7-values)
8. [Enums](#8-enums)
9. [Serialisation](#9-serialisation)
10. [Parsing (`Parser\PresentationParser`)](#10-parsing-parserpresentationparser)
11. [Validation](#11-validation)
12. [Content Search](#12-content-search)
13. [Mapping (Drupal entity arrays)](#13-mapping-drupal-entity-arrays)
14. [Exceptions](#14-exceptions)
15. [Untrusted Presentation input](#untrusted-presentation-input)

---

## 1. Conventions

These apply to every model class, so the tables below don't repeat them.

| Pattern | Meaning |
|---|---|
| `X::create($id, …)` | Static constructor. Only the `id` (where one exists) is needed. Other required properties can be set later and are checked by the validator. |
| `setX($value): static` | Sets a single-valued property. **Passing `null` unsets it.** |
| `getX(): ?T` | Returns a single-valued property, or `null`. |
| `addX($value): static` | Appends to a list property. |
| `getXs(): list<T>` | Returns a list property (e.g. `addHomepage()` → `getHomepages()`). Always an array. |
| `clearXs(): static` | Empties a list property. |
| Return `static` | Every mutator returns the same object, so you can chain calls or write them as separate statements. |
| URIs | Typed as `string`. They must be absolute `http(s)` URIs; the validator reports anything else. |
| Language maps | Methods typed `LanguageMap` also accept a plain `string`, which is converted with `LanguageMap::none()`, or an `array<lang, string>`, which is converted with `LanguageMap::from()`. |

---

## 2. Common resource methods

`Model\Resource` is the abstract base of Collection, Manifest, Canvas, Range, AnnotationPage, AnnotationCollection, Annotation and the content resources. **Phase 1**

| Method | Spec property | Notes |
|---|---|---|
| `setId(string $id)` / `getId()` | `id` | |
| `getType(): string` | `type` | Fixed per class. |
| `setLabel(?LanguageMap $label)` | `label` | |
| `setSummary(?LanguageMap $summary)` | `summary` | HTML subset allowed. |
| `addMetadata(MetadataEntry $entry)` | `metadata` | Order is kept. |
| `setRequiredStatement(?RequiredStatement $s)` | `requiredStatement` | **Only one** per resource. |
| `setRights(Rights\|string\|null $rights)` | `rights` | A string is validated with `Rights::uri()`. |
| `addProvider(Agent $agent)` | `provider` | |
| `addThumbnail(ContentResource $thumb)` | `thumbnail` | Usually an `Image`. |
| `addHomepage(string $url, ?LanguageMap $label = null, ?string $language = null, string $format = 'text/html')` | `homepage` | |
| `addSeeAlso(string $url, ?string $format = null, ?string $profile = null, ?LanguageMap $label = null, ?string $type = null, ?string $language = null)` | `seeAlso` | Type defaults to `Text` for `text/html` and `Dataset` otherwise. |
| `addRendering(string $url, LanguageMap $label, string $format, string $type = 'Text', ?string $language = null, ?string $profile = null)` | `rendering` | e.g. a PDF download, a plain-text transcript (cookbook recipe 0017), or ALTO OCR with profile `http://www.loc.gov/standards/alto/` (recipe 0068). Add one per language for transcripts in several languages. |
| `addService(Service $service)` | `service` | |
| `addPartOf(string $id, string $type, ?LanguageMap $label = null)` | `partOf` | |
| `addBehavior(Behavior $behavior)` | `behavior` | |
| `addAnnotationPage(AnnotationPage\|RawResource $page)` | `annotations` | Embedded or referenced, chosen at serialise time. |
| `setExtra(string $property, mixed $value)` | *(any)* | Escape hatch for properties and extensions the library doesn't model. Written out unchanged. |

### Which resources support which properties

✓ = allowed by the v3 spec; the validator warns about properties set on resources that don't allow them.

| Method | Collection | Manifest | Canvas | Range | AnnotationPage | AnnotationCollection | Annotation | Content |
|---|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|
| `setLabel` | ✓ req | ✓ req | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `setSummary`, `addMetadata`, `setRequiredStatement`, `setRights`, `addProvider` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `addThumbnail`, `addHomepage`, `addSeeAlso`, `addRendering`, `addService`, `addPartOf` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `addBehavior` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | — |
| `addAnnotationPage` | ✓ | ✓ | ✓ | ✓ | — | — | — | ✓ |
| `setNavDate`, `setNavPlace` | ✓ | ✓ | ✓ | ✓ | — | — | — | — |
| `setViewingDirection` | ✓ | ✓ | — | ✓ | — | — | — | — |
| `setPlaceholderCanvas`, `setAccompanyingCanvas` | ✓ | ✓ | ✓ | ✓ | — | — | — | — |

---

## 3. Resources

### 3.1 `Model\Collection` — done

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $id, ?LanguageMap $label = null): Collection` | | |
| `addItem(Manifest\|Collection\|ManifestReference $item)` | `items` | Always written in reduced form: `id`, `type`, `label`, `thumbnail`, `navDate`, `navPlace`. Cookbook recipes 0030, 0032, 0068, 0230 and 0318. |
| `getItems(): list<…>` | | |
| `setNavDate(?NavDate $d)` | `navDate` | |
| `setNavPlace(?NavPlace $p)` | `navPlace` | Adds the navPlace context. |
| `setViewingDirection(?ViewingDirection $v)` | `viewingDirection` | |
| `setPlaceholderCanvas(?Canvas $c)` / `setAccompanyingCanvas(?Canvas $c)` | | |
| `addTopLevelService(Service $s)` | `services` | Top-level only. |

### 3.2 `Model\Manifest` — Phase 1

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $id, ?LanguageMap $label = null): Manifest` | | |
| `addItem(Canvas $canvas)` | `items` | |
| `getItems(): list<Canvas>` | | |
| `canvas(string $id): ?Canvas` | | Finds a canvas by ID. |
| `removeItem(string $canvasId)` | | |
| `addTableOfContents(LanguageMap $label, ?string $base = null): Range` | `structures` | Adds and **returns** a numbered top Range, `{base}/1` (`$base` defaults to `{manifest}/range`). Build chapters on it with `Range::addChapter()`. Several tables of contents with the same base share one numbering. Cookbook recipe 0026. |
| `addStructure(Range $range)` / `getStructures()` / `clearStructures()` | `structures` | Any top-level Range. |
| `range(string $id): ?Range` | | Finds a Range at any depth. |
| `setStart(Canvas\|SpecificResource\|string\|null $start)` | `start` | A Canvas, or a SpecificResource for a point within one, e.g. with `PointSelector::t(120.5)` to start playback part way through (cookbook recipe 0015). `getStart()` returns the Canvas id or the SpecificResource. |
| `setNavDate(?NavDate $d)` | `navDate` | |
| `setNavPlace(?NavPlace $p)` | `navPlace` | Adds the navPlace context. |
| `setViewingDirection(?ViewingDirection $v)` | `viewingDirection` | |
| `setPlaceholderCanvas(?Canvas $c)` / `setAccompanyingCanvas(?Canvas $c)` | | |
| `addTopLevelService(Service $s)` | `services` | Shared service descriptions. |
| `setSearchService(?string $url, ?string $autocompleteUrl = null)` | `service` | Adds or replaces a `SearchService2`, with a nested `AutoCompleteService2` if a URL is given. `null` removes search. |
| `getSearchService(): ?SearchService2` | | |

### 3.3 `Model\Canvas` — Phase 1

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $id, ?int $width = null, ?int $height = null, ?float $duration = null): Canvas` | | Width and height must be given together. |
| `static forContent(string $id, (ContentResource&Spatial)\|(ContentResource&Temporal)\|Choice $content): Canvas` | | Copies width, height and duration from the content and paints it. Content without a size (`Text`, `UnsizedImage`) is rejected at type level; for a PDF, use `create()` with explicit dimensions and then `paint()`. |
| `setWidth(?int)` / `setHeight(?int)` / `setDimensions(int $w, int $h)` | `width`, `height` | |
| `setDuration(?float $seconds)` | `duration` | |
| `paint(Body $content, ?string $annotationId = null, ?string $pageId = null, ?string $target = null)` | `items` | Creates the painting AnnotationPage and Annotation. Content is usually a content resource or `Choice`; a `TextualBody` paints text (cookbook recipe 0561) and a `SpecificResource` paints part of an image (recipe 0299). IDs default to `{canvas}/page/painting` and `{canvas}/annotation/painting` (`…/painting-2` for further content). The target defaults to the whole canvas. `$pageId` is only used when the first painting page is created. |
| `paintedContent(): ?Body` | | The first painted body. |
| `addPaintingAnnotation(Annotation $a)` | `items` | Full control instead of `paint()`. |
| `addPaintingPage(AnnotationPage $page)` | `items` | Appends a prebuilt painting `AnnotationPage` (used by `PresentationParser` and custom multi-page canvases). |
| `getItems(): list<AnnotationPage>` | | Painting pages. |
| `addSupplement(Annotation $a, ?string $pageId = null)` | `annotations` | Adds the annotation to the Canvas's supplementing page, `{canvas}/page/supplementing` by default (created on first use). |
| `addTranscript(Text\|list<Text> $files, ?string $annotationId = null, ?string $pageId = null)` | `annotations` | Timed captions or a transcript (WebVTT) as a `supplementing` annotation on the whole Canvas. One file is the body; several (one per language) become a `Choice` so viewers can offer a language menu. Give each file a language and a label. The ID defaults to `{canvas}/annotation/transcript` (`…/transcript-2` for further calls). Without `$pageId`, the page `{canvas}/page/supplementing` is always embedded (`AnnotationPage::embedded()`), since nothing serves it. Cookbook recipes 0219 and 0074. |
| `supplementingAnnotations(): list<Annotation>` | | |
| `setAccompanyingImage(?Image $image, ?LanguageMap $label = null)` | `accompanyingCanvas` | Builds an image Canvas `{id}/accompanying`, sized to the image, and paints the image on it. A cover shown **during** audio playback (cookbook recipe 0014). `null` removes it. |
| `setPlaceholderImage(?Image $image, ?LanguageMap $label = null)` | `placeholderCanvas` | Builds an image Canvas `{id}/placeholder`. A cover or poster shown **before** playback (cookbook recipe 0013). `null` removes it. |
| `setAccompanyingCanvas(?Canvas $c)` / `setPlaceholderCanvas(?Canvas $c)` | | Full control. The given Canvas must not have its own placeholder or accompanying canvas (validated). |
| `setNavDate`, `setNavPlace`, `setPlaceholderCanvas`, `setAccompanyingCanvas` | | As for Manifest. |
| `reference(): array` | | `{id, type}`, for use as a target or `start`. |

### 3.4 `Model\Range`

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $id, ?LanguageMap $label = null): Range` | | A Range with your own ID. |
| `static numbered(IdSequence\|string $ids, ?LanguageMap $label = null): Range` | | Takes the next ID from the sequence (`{base}/1` for a new one). `Manifest::addTableOfContents()` calls this. |
| `addChapter(LanguageMap $label, Canvas\|string\|null $canvas = null, ?float $start = null, ?float $end = null): Range` | `items` | Adds a sub-range with the next number from this Range's sequence and **returns the new chapter**, so you can nest further chapters in it. With a Canvas, the chapter points at it, or at `$start`–`$end` seconds of it. Only on numbered Ranges. |
| `addItem(Range\|CanvasSegment\|SpecificResource $item)` | `items` | Sub-ranges are embedded; canvases are written as `{id, type: "Canvas"}` references. A `SpecificResource` with a selector lists part of a Canvas, e.g. an article's regions on a newspaper page (cookbook recipe 0025). |
| `addCanvas(Canvas\|string $canvas, ?float $start = null, ?float $end = null)` | `items` | Written as `…/canvas/1#t=0,302.05`. With only `$start`, the segment runs to the end (`#t=3971.24`). |
| `getItems(): list<Range\|CanvasSegment\|SpecificResource>` / `getRanges(): list<Range>` | | |
| `setStart(Canvas\|SpecificResource\|string\|null $start)` / `getStart()` | `start` | Canvas ID or `SpecificResource` marking where playback/display begins for this Range. |
| `setSupplementary(AnnotationCollection\|string\|null $collection)` / `getSupplementary(): ?AnnotationCollection` | `supplementary` | Links a supplementary `AnnotationCollection` (or URI converted to one). |
| `setNavDate(?NavDate $d)` / `getNavDate()` | `navDate` | Via `NavigationProperties`. |
| `setNavPlace(?NavPlace $p)` / `getNavPlace()` | `navPlace` | Via `NavigationProperties`; adds the navPlace context. |
| `setViewingDirection(?ViewingDirection $v)` / `getViewingDirection()` | `viewingDirection` | Via `ViewingDirectionProperty`. |
| `setPlaceholderCanvas(?Canvas $c)` / `getPlaceholderCanvas()` | `placeholderCanvas` | Via `NavigationProperties`. |
| `setAccompanyingCanvas(?Canvas $c)` / `getAccompanyingCanvas()` | `accompanyingCanvas` | Via `NavigationProperties`. |
| `setPlaceholderImage(?Image $image, ?LanguageMap $label = null)` / `setAccompanyingImage(?Image $image, ?LanguageMap $label = null)` | `placeholderCanvas`, `accompanyingCanvas` | Convenience helpers that build a sized cover Canvas `{id}/placeholder` or `{id}/accompanying` and paint `$image` onto it. `null` removes it. |
| `reference(): array` | | `{id, type}`. |

`Model\CanvasSegment::create(Canvas|string $canvas, ?float $start = null, ?float $end = null)` checks that `$start ≥ 0` and `$end > $start`. The validator reports a Range with no items (error), no label (warning), an invalid `start`/`supplementary` URI (error), a `start` or canvas not in the Manifest, a time segment on a canvas without a duration (error), and a segment that runs past the canvas duration (warning).

### 3.5 `Model\AnnotationPage` — done (`RawResource` items in Phase 2)

| Method | Spec property | Notes |
|---|---|---|
| `static create(?string $id = null): AnnotationPage` | | An ID is needed if the page is referenced or top-level. |
| `addItem(Annotation\|RawResource $a)` | `items` | |
| `addItems(iterable $annotations)` | `items` | |
| `getItems(): list<Annotation\|RawResource>` | | |
| `setPartOf(?AnnotationCollection $c)` / `getAnnotationCollection()` | `partOf` | Written first in `partOf`, as `{id, type}` plus whatever `label`, `total`, `first` and `last` the collection has (cookbook recipe 0309). |
| `setNext(AnnotationPage\|string\|null $p)` / `setPrev(…)` | `next`, `prev` | |
| `setStartIndex(?int $i)` | `startIndex` | |
| `isEmpty(): bool` | | |
| `embedded()` / `referenced()` / `embedAsConfigured()` | | Whether the page is written in full or as `{id, type}` where a resource lists it in `annotations`, overriding `SerializationOptions::$embedAnnotations`. `referenced()` needs an ID. `embedAsConfigured()` (the default) follows the option. Serialising the page itself always writes it in full, with `items` even when empty. |
| `getEmbedding(): ?bool` | | `true` embedded, `false` referenced, `null` as configured. |

### 3.6 `Model\AnnotationCollection` — done

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $id, ?LanguageMap $label = null): AnnotationCollection` | | |
| `static paged(string $id, ?LanguageMap $label, int $total, int $pageSize, callable $pageId): AnnotationCollection` | | `$pageId(int $n): string` builds each page URI. Sets `first` and `last`. |
| `setTotal(?int $n)` | `total` | |
| `setFirst(AnnotationPage\|string\|null $p)` / `setLast(…)` | `first`, `last` | Written as page IDs. |
| `page(int $n): AnnotationPage` | | Returns page *n* (from 1) with `id`, `partOf`, `startIndex`, `next` and `prev` already set. Only on a collection from `paged()`; throws `InvalidArgumentException` if *n* is out of range. |
| `pageCount(): int` | | |

### 3.7 `Model\Annotation` — done (`RawResource` bodies in Phase 2)

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $id, Motivation\|string $motivation): Annotation` | | A string is for custom motivations, e.g. `contentState`. |
| `addMotivation(Motivation\|string $m)` | `motivation` | An annotation can have several motivations. |
| `getMotivations(): list<…>` | | |
| `addBody(Body $body)` | `body` | Any `Annotation\Body\Body`: a content resource, `Choice`, `TextualBody`, `SpecificResource` or GeoJSON `Feature`. A single body is written as an object; several as an array. |
| `setBody(?Body $body)` | `body` | Replaces all bodies. |
| `setTarget(Canvas\|SpecificResource\|Reference\|string $target)` | `target` | A string can include a fragment (`…#xywh=…`). A Canvas is written as its ID; a `Reference` as `{id, type, partOf}` (a Canvas in another Manifest, cookbook recipes 0485 and 0540). |
| `addTarget(…)` | `target` | Several targets. |
| `getTargets(): list<…>` | | |
| `setStylesheet(?string $url)` / `setInlineStylesheet(?string $css)` | `stylesheet` | CSS for the `styleClass` of the annotation's SpecificResources: a URL (cookbook recipe 0045) or a `CssStylesheet` written in (recipe 0040). |
| `setTimeMode(?TimeMode $m)` | `timeMode` | |
| `setCreator(string\|Agent\|null $c)` | `creator` | `Annotation\Agent::person(string $id, ?string $name = null)` writes a `Person` with an ID and optional display name. A string writes a URI. |
| `setGenerator(?Software $s)` / `getGenerator(): ?Software` | `generator` | Software that produced the annotation. |
| `setCreated(?DateTimeInterface $d)` / `setModified(?DateTimeInterface $d)` | `created`, `modified` | Written in UTC. |
| `setStatus(?string $status)` / `getStatus(): ?string` | `schema:creativeWorkStatus` | Optional lifecycle/moderation status (e.g. `"Draft"`, `"Rejected"`). Null or empty removes it; setting it automatically includes `ContextRegistry::SCHEMA`. |
| `setCanonical(?string $canonical)` / `getCanonical(): ?string` | `canonical` | Canonical URI identifying the annotation across copies or migrations. Validated as an absolute HTTP(S) URI. |
| `addVia(string $uri)` / `setVia(?string $uri)` / `getVia(): list<string>` / `clearVia()` | `via` | Source URI(s) from which the annotation was derived. Serialised as a string (single) or array (multiple) and validated as absolute HTTP(S) URIs. |
| `setBodyValue(?string $bodyValue)` / `getBodyValue(): ?string` | `bodyValue` | Plain-text W3C `bodyValue` string. Satisfies the validator's body requirement when no `body` objects are present. |

### 3.8 `Model\ManifestReference` — done

A Collection member that is not built in full here, for example an external manifest.

| Method | Notes |
|---|---|
| `static create(string $id, ?LanguageMap $label = null, string $type = 'Manifest'): ManifestReference` | Use `type: 'Collection'` for a sub-collection; any other type is rejected. |
| `setLabel(?LanguageMap $l)` / `addThumbnail(ContentResource $t)` | |
| `setNavDate(?NavDate $d)` / `setNavPlace(?NavPlace $p)` | |

`Model\Reference` is a plain pointer, `{id, type}` with optional `partOf`: `Reference::create(string $id, string $type)`, `Reference::canvas(Canvas|string $canvas, ?string $partOf = null)` and `addPartOf(string $id, string $type = 'Manifest')`. Use it as an annotation target or a `SpecificResource` source.

### 3.9 `Model\RawResource` — Phase 2

| Method | Notes |
|---|---|
| `static fromJson(string $json): RawResource` | Throws `InvalidRawResourceException` on invalid JSON or a missing `type`. |
| `static fromArray(array $data): RawResource` | |
| `getType(): string` / `getId(): ?string` | Read from the data. |
| `toArray(): array` | The original data (the serialiser removes a nested `@context`). |

### 3.10 `Model\Agent` (provider) — Phase 1

| Method | Notes |
|---|---|
| `static create(string $id, LanguageMap $label): Agent` | |
| `addHomepage(…)` / `addSeeAlso(…)` | Same signatures as in §2. |
| `addLogo(Image $logo)` | |

---

## 4. Content resources

`Model\Content\ContentResource` is the shared base for everything that can be painted, used as a thumbnail, or used as an annotation body. **Phase 1**

| Method (all content resources) | Spec property |
|---|---|
| `setFormat(?string $mime)` / `getFormat(): ?string` | `format` (recommended, not required; `null` leaves it out) |
| `addLanguage(string $lang)` | `language` |
| `setProfile(?string $profile)` | `profile` |
| `addService(Service $s)` | `service` |
| `setLabel`, `addThumbnail`, `addAnnotationPage`, … | See §2 |

### Required properties are part of the type

Each content class's `create()` **requires** the properties that the resource needs to be usable on a Canvas, and the parameters are non-nullable. Leaving one out is flagged by your IDE and by PHPStan as you write the code. At runtime it's an `ArgumentCountError`/`TypeError` if one is missing, and an `InvalidArgumentException` if a value is out of range (≤ 0).

| Interface (`Model\Content\…`) | Guarantees | Implemented by |
|---|---|---|
| `Spatial` | `getWidth(): int`, `getHeight(): int` (both > 0) | `Image`, `Video` |
| `Temporal` | `getDuration(): float` (> 0) | `Sound`, `Video` |
| `ContentResource` | `getId(): string`, `getFormat(): string` | all of the above, plus `Text`, `Dataset` |

`Canvas::forContent()` reads these interfaces, so a Canvas built from a `Video` always gets its width, height and duration.

| Class | `type` | Constructor (all arguments required unless shown with a default) | Implements | Extra methods |
|---|---|---|---|---|
| `Image` | Image | `create(string $id, ?string $format, int $width, int $height)` | `Spatial` | `setDimensions(int $w, int $h)` |
| `UnsizedImage` | Image | `Image::withoutDimensions(string $id, ?string $format = null)` | — | For thumbnails, logos and annotation bodies whose size is unknown; leave out the format only if it isn't known either (cookbook recipes 0064 and 0234). It's a separate class that isn't `Spatial`, so `Canvas::forContent()` rejects it at type level, and the validator reports an **error** if it's painted with `paint()`. |
| `UnsizedVideo` | Video | `Video::withoutDimensions(string $id, string $format, float $duration)` | `Temporal` | A video whose size is unknown, on a Canvas with only a duration (cookbook recipe 0015). `setDuration(float)` |
| `Sound` | Sound | `create(string $id, string $format, float $duration)` | `Temporal` | `setDuration(float)` |
| `Video` | Video | `create(string $id, string $format, int $width, int $height, float $duration)` | `Spatial`, `Temporal` | `setDimensions(int $w, int $h)`, `setDuration(float)` |
| `Text` | Text | `create(string $id, string $format)` | — | |
| `Dataset` | Dataset | `create(string $id, string $format)` | — | |
| `Model3d` | Model | `create(string $id, string $format)` | — | |
| `Choice` | Choice | `create()` | — | `addItem(ContentResource $r)`: alternatives, e.g. different resolutions or languages. All items must have the same kind (all `Spatial`, all `Temporal`…). |

Required properties have no `null` setter: you can change them but not unset them.

### When the values come from data that might be incomplete

Values from a database can be `null`. Instead of checking each one yourself, use `fromNullable()`. It takes nullable arguments and throws **one** exception that names everything missing:

| Method | Throws |
|---|---|
| `Image::fromNullable(string $id, ?string $format, ?int $width, ?int $height): Image` | `IncompleteResourceException` |
| `Sound::fromNullable(string $id, ?string $format, ?float $duration): Sound` | `IncompleteResourceException` |
| `Video::fromNullable(string $id, ?string $format, ?int $width, ?int $height, ?float $duration): Video` | `IncompleteResourceException` |

`IncompleteResourceException` has `resourceType(): string` (`"Video"`), `missing(): list<string>` (e.g. `['height', 'duration']`) and `resourceId(): string`. Its message reads: *`Video https://stream.mux.com/abc.m3u8 is missing: height, duration`*.

---

## 5. Services

`Model\Service\Service` is the shared interface. **Done** (image and search services)

| Class | `type` | Constructor | Extra methods |
|---|---|---|---|
| `ImageService3` | ImageService3 | `create(string $id, string $profile = 'level0')` | `setDimensions(int $w, int $h)`, `addSize(int $w, int $h)`, `addTile(int $width, list<int> $scaleFactors, ?int $height = null)`, `setMaxWidth/Height/Area(?int)`, `addExtraFeature(string)`, `addExtraFormat(string)`, `addExtraQuality(string)`, `setProtocol(?string)`. A trailing `/` on the ID is removed, as the Image API requires. |
| `ImageService2` | ImageService2 | `create(string $id, string $profile = 'level0')` | Same as above. Written with `@id`/`@type` as Image API 2 requires. |
| `SearchService2` | SearchService2 | `create(string $id)` | `addService(AutoCompleteService2 $s)` |
| `AutoCompleteService2` | AutoCompleteService2 | `create(string $id)` | |
| `GenericService` | *(given)* | `create(string $id, string $type, ?string $profile = null)` | `setExtra(string $prop, mixed $v)` |

All services have `addService(Service $s)` for nested services. `ImageService3::fromInfoJson(array $info)` builds one from an `info.json` array that you have already fetched (the library never fetches it).

---

## 6. Annotation building blocks

### 6.1 `Annotation\Motivation` (enum) — Phase 1/2

| Case | Value | Source |
|---|---|---|
| `Painting` | painting | IIIF |
| `Supplementing` | supplementing | IIIF |
| `Commenting` | commenting | W3C |
| `Tagging` | tagging | W3C |
| `Describing` | describing | W3C |
| `Identifying` | identifying | W3C |
| `Classifying` | classifying | W3C |
| `Linking` | linking | W3C |
| `Highlighting` | highlighting | W3C |
| `Bookmarking` | bookmarking | W3C |
| `Questioning` | questioning | W3C |
| `Replying` | replying | W3C |
| `Assessing` | assessing | W3C |
| `Editing` | editing | W3C |
| `Moderating` | moderating | W3C |
| `Contextualizing` | contextualizing | IIIF Content Search 2 |

`Annotation\Body\Body` is the interface every annotation body implements: `ContentResource`, `Choice`, `TextualBody`, `SpecificResource` and `Value\Feature`. A `Choice` can hold content resources or TextualBodies (e.g. a comment in several languages, cookbook recipe 0346).

### 6.2 `Annotation\Body\TextualBody` — done (HTML sanitising in Phase 3)

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $value, ?string $language = null, ?string $format = 'text/plain'): TextualBody` | `value`, `language`, `format` | The language is a single tag such as `"en"`. Pass `format: null` to omit the format. Sanitize any HTML before passing it to the builder. |
| `static multilingual(array<lang, ?string> $values, string $format = 'text/plain'): list<TextualBody>` | | One body per non-empty language, e.g. `['en' => …, 'cy' => …]`. |
| `setId(?string $id)` | `id` | Optional. |
| `setValue(string)` / `setLanguage(?string)` / `setFormat(?string)` | | |
| `setPurpose(Motivation\|string\|null $p)` | `purpose` | e.g. `Tagging` on a tag body. |
| `setGenerator(?Software $s)` | `generator` | The software (e.g. AI model) that wrote the text: `{type: Software, name}`. Null means a person did. |

### 6.3 `Annotation\Target\SpecificResource` — done

| Method | Spec property | Notes |
|---|---|---|
| `static create(string\|Canvas\|Reference\|ContentResource\|TextualBody $source): SpecificResource` | `source` | A URI is written as a plain string; a Canvas or `Reference` as `{id, type}`; content and TextualBodies are embedded in full (an image to rotate, recipe 0040; a styled note, recipe 0045). |
| `static forCanvas(Canvas\|string $canvas, ?string $partOf = null): SpecificResource` | `source` (+ `partOf`) | A Canvas source; `$partOf` is the Manifest URI. e.g. a link to another page (recipe 0022). |
| `setId(?string $id)` | `id` | |
| `getSource()` / `getSourceId(): ?string` | | |
| `setSelector(?Selector $s)` | `selector` | Replaces all selectors. |
| `addSelector(Selector $s)` | `selector` | Several selectors, as alternatives. |
| `setPurpose(Motivation\|string\|null $p)` | `purpose` | |
| `setStyleClass(?string $c)` | `styleClass` | |
| `setLabel(LanguageMap\|string\|array\|null $l)` | `label` | e.g. the name of an identified entity: `LanguageMap::none('Ammanford')`. |
| `setGenerator(?Software $s)` | `generator` | The software that suggested this resource. |

`Annotation\Software`: `static create(string $name, ?string $id = null)`, written as `{id?, type: Software, name}`.

### 6.4 Selectors (`Annotation\Selector\…`)

| Class | Constructors | Output |
|---|---|---|
| `FragmentSelector` | `xywh(int $x, int $y, int $w, int $h, ?string $unit = null)` (`unit: 'pixel'` writes `xywh=pixel:…`), `xywhPercent(float …)`, `time(float $start, ?float $end = null)`, `fromValue(string $value, ?string $conformsTo = MEDIA_FRAGMENTS)` (any value unchanged; what the mappers use) | `{type: FragmentSelector, conformsTo: media-frags, value: "xywh=…" \| "t=…"}`; `fromValue(…, null)` leaves out `conformsTo`. `timeRange(): ?array{start, end}` and `static parseTime(string $fragment)` read a `t=` time (seconds or npt clock time), e.g. to sort transcript segments. |
| `SvgSelector` | `create(string $svg)` | `{type: SvgSelector, value}`. The SVG is checked to be well-formed. |
| `PointSelector` | `xy(int $x, int $y)`, `t(float $t)`, `create(?int $x, ?int $y, ?float $t)` | `{type: PointSelector, x, y, t}` |
| `TextQuoteSelector` | `create(string $exact, ?string $prefix = null, ?string $suffix = null)`, `fromMatch(string $text, string $query, int $context = 30, bool $caseSensitive = false): ?TextQuoteSelector` | `{type: TextQuoteSelector, prefix, exact, suffix}`. `fromMatch` trims truncated prefix/suffix to word boundaries and returns `null` when there is no match. |
| `TextPositionSelector` | `create(int $start, int $end)` (`0 <= start <= end`) | `{type: TextPositionSelector, start, end}` |
| `CssSelector` | `create(string $value)` (non-empty CSS selector) | `{type: CssSelector, value}` |
| `RangeSelector` | `create(Selector $startSelector, Selector $endSelector)` | `{type: RangeSelector, startSelector, endSelector}` |
| `ImageApiSelector` | `create(?string $region = null, ?string $size = null, ?string $rotation = null, ?string $quality = null, ?string $format = null)` | `{type: ImageApiSelector, …}` |

Every selector implements `Annotation\Selector\Selector`:
- `getRefinedBy(): ?Selector` and `withRefinedBy(?Selector $selector): static` — immutable selector chaining (e.g. an `SvgSelector` refined by a temporal `FragmentSelector` for spatial annotations on video). Serialised recursively as `refinedBy`.
- `toFragment(): ?string` — returns the URI fragment form (`xywh=…`, `t=…`) when there is one (returns `null` if refined by another selector).
- `toArray(): array` — JSON-LD array representation.

---

## 7. Values

All of these live in `Value\…`. Invalid input throws `InvalidArgumentException` when the value is created. **Phase 1** (NavPlace: Phase 3)

### 7.1 `LanguageMap`

| Method | Notes |
|---|---|
| `static from(array<string, string\|list<string>\|null> $values): LanguageMap` | Drops `null` and `''`. Keys must be BCP 47 codes or `none`. |
| `static none(string\|list<string> ...$values): LanguageMap` | Language-neutral. |
| `static empty(): LanguageMap` | |
| `with(string $lang, string\|list<string> $values): LanguageMap` | Returns a copy with the language added. |
| `get(string $lang): list<string>` | |
| `first(string ...$preferred): ?string` | First value in the preferred languages, then any language. |
| `languages(): list<string>` | |
| `isEmpty(): bool` | Empty maps are left out of the output. |
| `map(callable $fn): LanguageMap` | Applies `$fn(string $value, string $lang)` to each value (e.g. sanitising). |
| `toArray(): array` | |

### 7.2 Others

| Class | Methods |
|---|---|
| `MetadataEntry` | `create(LanguageMap $label, LanguageMap $value)`, `getLabel()`, `getValue()` |
| `RequiredStatement` | `create(LanguageMap $label, LanguageMap $value)`, `getLabel()`, `getValue()`, `appendValue(LanguageMap $more, string $separator = ' ')` |
| `Rights` | `uri(string $uri)` (allows `creativecommons.org/licenses/…`, `creativecommons.org/publicdomain/…`, `rightsstatements.org/vocab/…`), `static allowNamespace(string $prefix)` (for registered extensions), `__toString()` |
| `NavDate` | `fromDate(int $y, int $m = 1, int $d = 1)`, `fromDateTime(DateTimeInterface $dt)`, `fromString(string $xsdDateTime)`, `__toString()` (always `…Z`) |
| `NavPlace` | A GeoJSON FeatureCollection. `create(?string $id = null)`, `point(float $lat, float $lon, ?LanguageMap $label = null)`, `polygon(list<array{float, float}> $lonLat, ?LanguageMap $label = null)`, `addFeature(Feature $f)`, `setId(?string)`, `getFeatures()`, `toArray()`. Using one adds the navPlace context. Cookbook recipes 0154, 0240 and 0318. |
| `Feature` | A GeoJSON Feature. `point(float $lat, float $lon, ?LanguageMap $label = null)`, `polygon(list<array{float, float}> $lonLat, …)`, `geometry(string $type, array $coordinates, …)` for other geometry types, `setId(?string)`, `setLabel(?LanguageMap)`, `toArray()`. Coordinates are written in GeoJSON order, `[longitude, latitude]`. Also an annotation body that geolocates part of a Canvas (cookbook recipe 0139), which adds the GeoJSON context. |

---

## 8. Enums

| Enum | Cases |
|---|---|
| `Value\Behavior` | `AutoAdvance`, `NoAutoAdvance`, `Repeat`, `NoRepeat`, `Unordered`, `Individuals`, `Continuous`, `Paged`, `FacingPages`, `NonPaged`, `MultiPart`, `Together`, `Sequence`, `ThumbnailNav`, `NoNav`, `Hidden` |
| `Value\ViewingDirection` | `LeftToRight`, `RightToLeft`, `TopToBottom`, `BottomToTop` |
| `Value\TimeMode` | `Trim`, `Scale`, `Loop` |
| `Validation\Severity` | `Error`, `Warning` |

---

## 9. Serialisation

### 9.1 `Serializer\V3\Serializer` (implements `Serializer\SerializerInterface`) — Phase 1

| Method | Notes |
|---|---|
| `__construct(?ContextRegistry $contexts = null, ?HtmlSanitizer $sanitizer = null)` | |
| `serialize(Resource\|RawResource\|SearchResponse $resource, ?SerializationOptions $options = null): string` | JSON string. The given resource is the top level and gets `@context`. |
| `normalize(…same…): array` | The same as an array, before JSON encoding. |
| `version(): string` | `"3.0"` |

### 9.2 `Serializer\SerializationOptions`

| Option (constructor arg) | Default | Effect |
|---|---|---|
| `embedAnnotations: bool` | `false` | `true` writes `annotations` pages in full; `false` writes `{id, type}` only. A page that has called `embedded()` or `referenced()` is written that way whatever this says. |
| `strict: bool` | `false` | Validates first and throws `InvalidResourceException` on any error. |
| `pretty: bool` | `false` | Pretty-printed JSON. |
| `sanitizeHtml: bool` | `true` | Runs `HtmlSanitizer` over language map values that are HTML. |
| `includeContext: bool` | `true` | Set to `false` to leave out `@context`, e.g. when inserting the output into another document. |

`SerializationOptions` also has a `with(...)` method that returns a modified copy.

### 9.3 `Serializer\ContextRegistry`

| Method / Constant | Notes |
|---|---|
| `const PRESENTATION_3` | `'http://iiif.io/api/presentation/3/context.json'` |
| `const NAVPLACE` | `'http://iiif.io/api/extension/navplace/context.json'` — added automatically when any `navPlace` is written. |
| `const GEOJSON` | `'http://geojson.org/geojson-ld/geojson-context.jsonld'` — added automatically for a GeoJSON `Feature` annotation body. |
| `const SCHEMA` | `['schema' => 'http://schema.org/']` — added automatically whenever an annotation writes `schema:creativeWorkStatus`. |
| `static default(): ContextRegistry` | The Presentation 3 context only. |
| `register(string\|array $context, callable $isUsed)` | `$isUsed(Resource $root): bool`, e.g. for a custom extension. Registered contexts come before the presentation context. |
| `contextFor(Resource $root, list<string\|array<string, string>> $used = []): string\|list<string\|array<string, string>>` | `$used` comes first. The serialiser passes the contexts of what it wrote (`NAVPLACE`, `GEOJSON`, `SCHEMA`). A referenced annotation page doesn't bring its contexts with it; they are added when the page itself is served. |

---

## 10. Parsing (`Parser\PresentationParser`)

`Parser\PresentationParser` deserialises full IIIF Presentation 3.0 JSON-LD into the typed model hierarchy for inspection, modification, validation, and idempotent round-tripping.

| Method | Notes |
|---|---|
| `__construct(int $maxBytes = 10_485_760, int $maxDepth = 128, Validator $validator = new Validator())` | Stateless/reentrant; byte limit (default 10 MiB) and JSON depth limit guard against oversized payloads. |
| `parse(string\|array $input, bool $strict = false): Resource` | Dispatches on `type` (`Manifest`, `Collection`, `Canvas`, `Range`, `AnnotationPage`, `AnnotationCollection`, `Annotation`, or content resource). Throws `InvalidResourceException` on malformed input or (when `$strict` is `true`) any `Validator` error. |
| `parseManifest(string\|array $input, bool $strict = false): Manifest` | Parses and asserts `type: "Manifest"`. |
| `parseCollection(string\|array $input, bool $strict = false): Collection` | Parses and asserts `type: "Collection"`. |
| `parseRange(string\|array $input, bool $strict = false): Range` | Parses and asserts `type: "Range"`. |
| `parseCanvas(string\|array $input, bool $strict = false): Canvas` | Parses and asserts `type: "Canvas"`. |
| `parseAnnotationPage(string\|array $input, bool $strict = false): AnnotationPage` | Parses and asserts `type: "AnnotationPage"`. |
| `parseAnnotation(string\|array $input, bool $strict = false): Annotation` | Parses and asserts `type: "Annotation"`. |

Unknown/extension properties on resources and services are preserved via `setExtra()` so custom JSON-LD fields survive round-trips.

### `PresentationParser` vs `PresentationInput`

| Aspect | `Parser\PresentationParser` | `Input\PresentationInput` |
|---|---|---|
| Intended input | Full IIIF Presentation 3.0 documents (Manifests, Collections, Canvases, Ranges, Annotations, services, `navPlace`, selectors) | Untrusted client/editor submissions of `Collection` listings, `Range`, or `structures` arrays |
| Unknown properties | Preserved via `setExtra()` for round-trip fidelity | Rejected immediately with error rule `input-property` |
| Text handling | Preserves HTML and language map values as given | Strips all HTML/entities/control chars to plain text (`input-sanitized` warning) |
| Error reporting | Throws `InvalidResourceException` | Returns `InputResult` (`isValid()`, `violations`, `resource`, `data`, `toJson()`) |

---

## 11. Validation

### 11.1 `Validation\Validator`

Stateless/reentrant across calls.

| Method | Notes |
|---|---|
| `validate(Resource\|SearchResponse $resource, ?Manifest $manifest = null): list<Violation>` | Walks the whole tree. The optional Manifest provides context for standalone Ranges. |
| `isValid(Resource\|SearchResponse $resource, ?Manifest $manifest = null): bool` | `true` if there are no `Error`s. Warnings are allowed. |
| `addRule(Rule $rule)` | Custom rules (`Validation\Rule` interface: `check(Resource $r, string $path): iterable<Violation>`). |

### 11.2 `Validation\Violation`

Read-only properties: `Severity $severity`, `string $path` (e.g. `items[0].items[0].items[0].body.width`), `string $message`, `?string $rule`.

### 11.3 Built-in validation rules

| Rule | Severity | Trigger |
|---|---|---|
| `id-required` | Error | Non-`AnnotationPage` resource has no `id`. |
| `id-uri` | Error | Resource `id`, Collection member `id`, or `Range::$supplementary` `id` is not an absolute `http(s)` URI. |
| `link-uri` | Error | `homepage`, `seeAlso`, `rendering`, or `partOf` link `id` is not an absolute `http(s)` URI. |
| `provider-uri` | Error | Provider `Agent` `id` is not an absolute `http(s)` URI. |
| `provider-label` | Error | Provider `Agent` has an empty label. |
| `service-uri` | Error | Service (or nested service) `id` is not an absolute `http(s)` URI. |
| `behavior-target` | Error | A `Behavior` is used on a resource type that does not allow it under Presentation 3.0. |
| `behavior-disjoint` | Error | Mutually exclusive behaviors (e.g. `paged` and `continuous`, `facing-pages` and `non-paged`, `auto-advance` and `no-auto-advance`) are combined on the same resource. |
| `page-id` | Warning | An attached `AnnotationPage` has no `id` (can only be embedded, not referenced). |
| `non-painting-motivation` | Error | An annotation inside `annotations` has motivation `painting`. |
| `collection-label` | Error | `Collection` has no label. |
| `collection-member-label` | Warning | `Collection` member has no label. |
| `manifest-label` | Error | `Manifest` has no label. |
| `manifest-items` | Error | `Manifest` has no Canvases. |
| `duplicate-canvas-id` | Error | Two Canvases in a `Manifest` share the same `id`. |
| `duplicate-range-id` | Error | Two Ranges in a `Manifest`'s `structures` tree share the same `id`. |
| `manifest-start` | Warning | `Manifest::$start` does not match any Canvas in the Manifest. |
| `range-label` | Warning | `Range` has no label. |
| `range-items` | Error | `Range` has no items. |
| `range-start-uri` | Error | `Range::$start` is not an absolute `http(s)` URI. |
| `range-start` | Warning | `Range::$start` does not match any Canvas in the Manifest. |
| `range-canvas-uri` | Error | `Range` item canvas reference is not an absolute `http(s)` URI. |
| `range-canvas` | Error | `Range` item canvas reference is not a Canvas in the Manifest. |
| `range-time` | Error / Warning | Error when a time segment targets a Canvas with no duration; Warning when it runs past the Canvas duration. |
| `canvas-extent` | Error | `Canvas` has neither paired `width`/`height` nor `duration`. |
| `painting-motivation` | Error | An annotation inside `Canvas::$items` does not have motivation `painting`. |
| `painted-image-size` | Error | An `UnsizedImage` is painted on a Canvas (including as a `SpecificResource` source). |
| `canvas-dimensions` | Error | Spatial content (`Image`, `Video`, or `SpecificResource` wrapping one) is painted on a Canvas without `width`/`height`. |
| `canvas-duration` | Error | Temporal content (`Sound`, `Video`, `UnsizedVideo`, or `SpecificResource` wrapping one) is painted on a Canvas without `duration`. |
| `cover-nesting` | Error | A `placeholderCanvas` or `accompanyingCanvas` has its own `placeholderCanvas` or `accompanyingCanvas`. |
| `annotation-motivation` | Error | `Annotation` has no motivation. |
| `annotation-target` | Error | `Annotation` has no target. |
| `annotation-target-uri` | Error | `Annotation` target URI is not an absolute `http(s)` URI. |
| `annotation-canonical-uri` | Error | `Annotation::$canonical` is not an absolute `http(s)` URI. |
| `annotation-via-uri` | Error | An entry in `Annotation::$via` is not an absolute `http(s)` URI. |
| `annotation-body` | Error | An annotation with a body-requiring motivation has neither `body` nor `bodyValue`. |
| `annotation-linking-body` | Error | A `linking` annotation links to more than one non-text resource. |
| `supplement-language` | Warning | A `supplementing` `Text` file (caption/transcript) has no language. |
| `choice-items` | Error | `Choice` has no items. |
| `choice-kinds` | Warning | `Choice` mixes different content types. |

---

## 12. Content Search

### 11.1 `Search\SearchResponse` — done

A IIIF Content Search 2.0 response, serialised with `Serializer` (with the Search 2 context, `SearchResponse::CONTEXT`) and checked with `Validator`, which validates each result. `items` is always written, so no results is `items: []`.

| Method | Spec property | Notes |
|---|---|---|
| `static create(string $requestUrl): SearchResponse` | `id` | |
| `setPaging(int $total, int $pageSize, int $page, callable $pageUrl, ?string $collectionUrl = null)` | `partOf`, `startIndex`, `next`, `prev` | `$pageUrl(int $n): string`. Pages are numbered from 0. The collection (`partOf`) is `$collectionUrl`, by default the response URL without its `page` parameter. |
| `addResult(Annotation $annotation, TextQuoteSelector\|list<TextQuoteSelector>\|null $match = null)` | `items` (+ `annotations`) | A match creates a `contextualizing` annotation that targets the result, written in one embedded AnnotationPage. |
| `getResults(): list<Annotation>` / `getMatches()` | | |
| `getTotal()`, `getStartIndex()`, `getCollectionId()`, `getFirst()`, `getLast()`, `getNext()`, `getPrev()` | | The paging as written; `next` and `prev` are null on the last and first pages. |
| `isEmpty(): bool` | | |

---

## 13. Mapping (Drupal entity arrays)

The input is a **Drupal-normalised entity array** (`$entity->toArray()` or decoded REST JSON). Use `MappingConfig` for your field names and supply resolvers for site-specific lookups.

**Field specs.** Wherever a config method takes a `$field`, it accepts a `FieldSpec`:
- `string`: one field; the value goes to the default language (or `none`)
- `array<lang, string>`: one field per language
- `callable(array $entity): mixed`: anything custom; return `null` to skip

### 12.1 Helpers (`Mapping\…`)

| Class | Methods |
|---|---|
| `FieldReader` — done | A field spec is a field name, `"field.property"` (one property of a field's items: a reference such as `"field_canvas_key.target_id"`, or one part of a compound field such as `"field_resource.title_cy"`; the parser writes it the same way), or a `Closure(array $entity)`. `static property($spec): ?array{field, property}` splits the dotted form. `static values(array $entity, $spec, string ...$properties): list<scalar>` (non-empty values; properties default to `value`, `target_id`, `uri`), `static aligned(…): list<?scalar>` (empty values kept as null, to line up with another field), `static string(…): ?string` (the first value), `static links(array $entity, $spec): list<array{uri, title}>`, `static references(array $entity, $spec): array<int, array>` (normalized reference items, keyed by original position), `static name($spec): string`. |
| `LanguageFields` | `static read(array $entity, string\|array\|Closure $spec, ?string $defaultLanguage = null, ?callable $transform = null): LanguageMap` (resolves a text field spec to a language map), `static fromTranslations(array<lang, array> $translations, string $field, ?callable $transform = null): LanguageMap` |
| `HtmlSanitizer` | `sanitize(string $html): string` (keeps IIIF-allowed tags and safe link/image attributes), `toPlainText(string $html): string`, `isHtml(string $value): bool` |
| `GeoPoint` | `static fromField(array $entity, string $field, ?LanguageMap $label = null): ?NavPlace` (reads a Drupal geofield: `lat`/`lon`, or WKT `POINT (lon lat)`) |
| `IsoDate` | `static toNavDate(?string $value): ?NavDate` (ISO 8601 date or date-time; `null` if incomplete). The default parser for `navDate()`. |
| `IdStrategy` | `manifest(int\|string $item)`, `canvas(int\|string $item, int\|string $key)`, `annotation(int\|string $item, int\|string $key)`, `annotationPage(int\|string $item, string $name)`. Reverse lookup uses `parseManifest(string $uri): ?string`, `parseCanvas(string $uri): ?array{item, key}`, and `parseAnnotation(string $uri): ?array{item, key}`. |
| `PublishingIdStrategy extends IdStrategy` | Adds `collection(int\|string $item)`, `search(int\|string $item)` and `autocomplete(int\|string $item)`. |
| `TemplateIdStrategy implements PublishingIdStrategy` | `__construct(string $base, array<string, string> $templates = [])`. Templates use `{base}`, `{item}`, `{key}`, and `{name}`. See the [default templates](USAGE.md#21-ids-and-uris) in the usage guide. |

### 12.2 Resolver interfaces (`Mapping\Resolver\…`): implemented by you

| Interface | Methods |
|---|---|
| `MediaResolver` | `resolve(string $field, array $reference): ?MediaResult` (`null` skips the reference) |
| `MediaResult` (value) | `static create(int\|string $key, ContentResource\|Choice $content, Image\|UnsizedImage\|null $thumbnail = null, ?int $width = null, ?int $height = null)`. Use a stable canvas key, e.g. a file ID. Optional dimensions can size a Canvas for content like a PDF. A sized thumbnail can also serve as a video poster. |
| `TermResolver` | `label(array $reference): ?LanguageMap` |
| `RightsResolver` | `resolve(array $entity): RightsResult` |
| `MapRightsResolver` (provided) | `static fromField(string $field, array<string, RightsResult> $map, ?RightsResult $default = null): MapRightsResolver`: looks up a code field in a table you supply. `with(string $code, RightsResult $r): static` |
| `RightsResult` (value) | `static uri(Rights $r)`, `static statement(LanguageMap $s)`, `static both(Rights $r, LanguageMap $s)`, `static none()`, `getRights(): ?Rights`, `getStatement(): ?LanguageMap` |

### 12.3 `Mapping\MappingConfig`

Starts empty. Every method returns `static`. Labels (`$label`) are `array<lang, string>` or a `LanguageMap`.

| Method | Maps to |
|---|---|
| `static create()` / `static fromArray(array $config)` | `fromArray` takes the same settings as a plain array (e.g. from Drupal config or YAML); callables are PHP-only |
| `defaultLanguage(?string $lang)` | language used for single-field specs (default: `none`) |
| `missingLanguage(MissingLanguage $policy)` | `Omit` (default) or `FallbackToNone`. When a configured translation is empty, the latter uses the default or first available text as a language-neutral fallback. |
| `label($field)` / `summary($field, bool $html = false)` | `label`, `summary` |
| `metadata($field, $label, bool $html = false, bool $translatable = true)` | a `metadata` entry. With `translatable: false`, the value is read once from the primary entity and written as `none`, not repeated under every translation's language (a callback's `LanguageMap` and a `[lang => field]` spec are kept as they are) |
| `termMetadata($field, $label)` | a `metadata` entry from taxonomy references (via `TermResolver`) |
| `requiredStatement($label, $value, bool $translatable = true)` | `requiredStatement`; a `RightsResolver` statement is added to the value. Values with markup are sanitised as HTML, and plain text stays plain; when an HTML licence is added to a plain credit, the joined value is written as HTML. `translatable` as for `metadata()` |
| `transcripts(string $field, string $for, string $languageKey = 'langcode', bool $downloads = false)` | WebVTT transcripts: each reference in `$field` resolves (via `MediaResolver`) to a `Text` or a `Choice` of them, added with `Canvas::addTranscript()` to the first audio or video Canvas from the `canvases($for)` field. A file with no language gets the reference's `$languageKey` value. `downloads: true` also adds each file to the Canvas's `rendering`. With no audio or video Canvas, the transcripts are skipped with a `mapping-transcript` warning in `issues()` |
| `navDate($field)` | `navDate`; a string field is parsed with `IsoDate`, use a callable for other formats |
| `navPlace($field)` | `navPlace`, via `GeoPoint` |
| `homepage(callable $fn)` | `homepage`; `$fn(array $e)` returns a list of URL strings or `['id', 'label'?, 'language'?, 'format'?]` arrays |
| `seeAlso(callable $fn)` / `rendering(callable $fn)` | `seeAlso` / `rendering`; lists of `['id', 'format'?, 'type'?, 'label'?, 'language'?, 'profile'?]` arrays. Entries with an empty `id` are skipped. |
| `members(string $field)` | Collections: the reference field that lists members; the member arrays passed to `CollectionMapper::map()` are ordered to match it |
| `thumbnail($field)` | manifest `thumbnail` (via `MediaResolver`) |
| `canvases(string $field)` | one Canvas per media reference, in call order |
| `documents(string $field, bool $paintWhenAlone = false)` | `rendering`, plus a Canvas when the entity has no other media |
| `coverImage(?string $field)` | audio → `accompanyingCanvas`, video → `placeholderCanvas` (falling back to the `MediaResult` thumbnail), plus manifest `thumbnail` |
| `coverImageAsPlaceholder(bool $also = false)` | audio: also use the cover as `placeholderCanvas` |
| `externalManifest(?string $field)` | field holding an external manifest URI; such entities aren't mapped |
| `search(bool $enabled = true, ?string $url = null, bool $autocomplete = true, ?string $autocompleteUrl = null)` | `SearchService2` (+ `AutoCompleteService2`). Off by default; URLs may contain `{item}`; defaults come from `IdStrategy` |
| `itemId($field = 'nid')` | the `{item}` value used in IDs |
| `incompleteMedia(IncompleteMedia $policy)` | what to do when a `MediaResolver` throws `IncompleteResourceException`: `Throw` (default), or `Skip` (leave that media out and record an issue) |
| `extra(callable $fn)` | `$fn(Manifest $m, array $entity): void`, run last, for anything else |

### 12.4 Mappers (`Mapping\…`)

| Class | Methods |
|---|---|
| `ManifestMapper` | `__construct(IdStrategy $ids, MappingConfig $config, MediaResolver $media, ?TermResolver $terms = null, ?RightsResolver $rights = null)`, `map(array $entity): Manifest`, `mapTranslations(array<lang, array> $translations): Manifest`, `mapReference(array $entity): ManifestReference`, `mapReferenceTranslations(array<lang, array> $translations): ManifestReference`, `hasExternalManifest(array $entity): bool`, `externalManifestUri(array $entity): ?string`, `issues(): list<Violation>` (warnings from the last `map()`, e.g. skipped incomplete media) |
| `CollectionMapper` | `__construct(PublishingIdStrategy $ids, MappingConfig $config, ManifestMapper $members, ?MediaResolver $media = null, ?TermResolver $terms = null)` (`$media`/`$terms` for the collection's own thumbnail and term metadata), `map(array $collection, iterable $members): Collection`, `mapTranslations(array<lang, array> $collectionTranslations, iterable<array<lang, array>> $memberTranslations): Collection`, `mapMember(array $entity): ManifestReference`, `mapMemberTranslations(array<lang, array> $translations): ManifestReference`, `issues(): list<Violation>` for the collection's own fields. |
| `AnnotationMappingConfig` — done | `create()`, `item($field)`, `key($field = 'nid')`, `motivation($field)`, `defaultMotivation(?Motivation $m)`, `targetCanvas($field)`, `targetUri($field)`, `targetManifest($field)` (whole external manifest or a canvas's `partOf`), `selector($value, $type = null)` (point values are `x,y`, `x,y,t` or `,,t`), `label($fields)`, `body($fields, string $format = 'text/plain')` (format may also be a field), `textChoice(bool $choice = true)` (text in several languages as one `Choice`, as in cookbook recipe 0346), `generator($fields)`, `annotationGenerator($field)`, `classification($field)`, `bodyPurpose($field)`, `resources($field, bool $title = true)` (a link field, whose title is the resource's language-neutral `label.none`; with `title: false`, a plain URI field, and a language-neutral name is saved in every `resourceLabel()` language), `resourceGenerator($field)`, `resourceManifest($field)`, `resourceFormat($field)`, `resourceLabel([lang => field])` (aligned with `resources()`), `creator($field, $name = null)` (creator URI and optional display name field or closure), `created($field)`, `modified($field)`, `status($field, array<array-key, string> $map)` (moderation state written as `schema:creativeWorkStatus`; values missing from `$map` are left out), `rule(Motivation\|string $m, string $label, string $body, string $resources)` (which fields a motivation uses: `UNUSED`, `OPTIONAL_ONE`, `OPTIONAL_MANY`, `REQUIRED_ONE`, `REQUIRED_MANY`; defaults in `DEFAULT_RULES`). `$fields` is `[lang => field]` or one field for text with no language. Planned: `fromArray()`. |
| `AnnotationMapper` — done | `__construct(IdStrategy $ids, AnnotationMappingConfig $config)`, `map(array $entity): Annotation`, `mapPages(iterable $entities, string $groupBy = self::GROUP_BY_CANVAS): array<array-key, AnnotationPage>`, `check(array $entity): list<Violation>` (errors for missing or extra values, warnings for fields the motivation doesn't use); constants `GROUP_BY_CANVAS`, `GROUP_BY_MOTIVATION` and `GROUP_BY_ITEM` (one page per item, named `annotations`) |
| `AnnotationParser` — done | `__construct(IdStrategy $ids, AnnotationMappingConfig $config)`, `parse(array\|string $annotation, int\|string\|null $item = null, Manifest\|array\|null $manifest = null): array<field, list<array>>` converts annotation JSON to fields. Supply a Manifest or list of canvas IDs to reject targets on unknown canvases. Throws `InvalidResourceException` for unsupported or unmapped input. Accepts and discards site-managed properties (`id`, `creator`, `created`, `modified`, `schema:creativeWorkStatus`). A format field is always filled, with `AnnotationMappingConfig::DEFAULT_FORMAT` when there is no text. |
| `ExternalAnnotationPageMapper` | `__construct(IdStrategy $ids, AnnotationMapper $annotations)`, `map(array $item, iterable $annotations, string $name = 'external'): AnnotationPage` |

---

## 14. Exceptions

Every library exception implements `Exception\IiifException`.

| Exception | Thrown when |
|---|---|
| `\InvalidArgumentException` | A value can never be valid (a bad URI, language code, rights URI, dimension or SVG). |
| `Exception\InvalidResourceException` | Strict serialisation finds errors. `violations(): list<Violation>` lists them. |
| `Exception\IncompleteResourceException` | `Image`/`Sound`/`Video::fromNullable()` is given `null` for a required property. `missing()` lists them. |
| `\ArgumentCountError` / `\TypeError` | (PHP) A required constructor argument is missing or `null`. Static analysis flags this before runtime. |
| `Exception\InvalidRawResourceException` | `RawResource` is given invalid JSON or JSON with no `type`. |
| `Exception\ExternalManifestException` | `ManifestMapper::map()` is called on an entity whose `externalManifest()` field is set. |
| `Exception\MappingException` | A required source field is missing or malformed in the input array (the message names the field). |
| `\OutOfRangeException` | `AnnotationCollection::page()` is asked for a page that doesn't exist. |

## Untrusted Presentation input

`Pcw\Iiif\Presentation\Input\PresentationInput`

- `__construct(int $maxBytes = 1048576, int $maxDepth = 64, ?int $maxRangeLevels = null)`: positive byte limit, JSON nesting limit between 4 and 512, and optionally how deeply Ranges may nest (a top-level Range is level 1; e.g. 2 for chapters with sections). Deeper Ranges are an error with rule `input-range-levels`.
- `collection(string|array|stdClass $input): InputResult`: collection listing with Manifest/Collection references.
- `range(string|array|stdClass $input, ?Manifest $manifest = null): InputResult`: a Range and nested ranges/canvas references, with optional Image thumbnails.
- `structures(string|array|stdClass $input, ?Manifest $manifest = null): InputResult`: the structures array, optionally checked against a Manifest.

`InputResult` exposes readonly `resource`, `data`, `violations`, plus `isValid(): bool` and `toJson(): string`. Invalid input has no model or cleaned data; serializing it throws LogicException. Successful structures input returns a list of Range models.

`Validator::validate(Resource $resource, ?Manifest $manifest = null)` also accepts a Manifest context for standalone Range checks. The context is cleared after each call.

See [Accepting untrusted collection and structures JSON](USAGE.md#accepting-untrusted-collection-and-structures-json) for the supported subset, plain-text sanitization policy, errors, limits and rendering requirements.
