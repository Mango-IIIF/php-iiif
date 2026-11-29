<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Serializer\V3;

use Pcw\Iiif\Presentation\Annotation\Agent as CreatorAgent;
use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\Selector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Annotation\Software;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Model\Agent;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\AnnotationCollection;
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\CanvasSegment;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Content\Spatial;
use Pcw\Iiif\Presentation\Model\Content\Temporal;
use Pcw\Iiif\Presentation\Model\LinkedResource;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Model\Reference;
use Pcw\Iiif\Presentation\Model\Resource;
use Pcw\Iiif\Presentation\Model\Service\AbstractService;
use Pcw\Iiif\Presentation\Model\Service\GenericService;
use Pcw\Iiif\Presentation\Model\Service\ImageService;
use Pcw\Iiif\Presentation\Model\Service\ImageService2;
use Pcw\Iiif\Presentation\Model\Service\Service;
use Pcw\Iiif\Presentation\Search\SearchResponse;
use Pcw\Iiif\Presentation\Serializer\ContextRegistry;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\SerializerInterface;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\Feature;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\NavPlace;

/**
 * Writes the model as IIIF Presentation API 3.0 JSON-LD.
 *
 * Rules applied everywhere:
 * - `@context` only on the top-level resource, with the Presentation context last; the navPlace
 *   and GeoJSON contexts are added when navPlace or a Feature body is written;
 * - empty values (null, [], empty language maps) are left out, except a Canvas's or AnnotationPage's `items`;
 * - single bodies, targets, motivations and selectors are written as a value, several as an array;
 * - `annotations` pages are written as {id, type} references unless embedAnnotations is set, or
 *   the page itself says otherwise (AnnotationPage::embedded() / referenced());
 * - Collection members are written in reduced form (id, type, label, thumbnail, navDate, navPlace).
 */
final class Serializer implements SerializerInterface
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var list<string> extension contexts used by what has been written so far */
    private array $usedContexts = [];

    public function __construct(
        private readonly ContextRegistry $contexts = new ContextRegistry(),
        private readonly Validator $validator = new Validator(),
    ) {
    }

    public function version(): string
    {
        return '3.0';
    }

    public function serialize(Resource|SearchResponse $resource, ?SerializationOptions $options = null): string
    {
        $options ??= new SerializationOptions();

        return json_encode($this->normalize($resource, $options), self::JSON_FLAGS | ($options->pretty ? JSON_PRETTY_PRINT : 0));
    }

    public function normalize(Resource|SearchResponse $resource, ?SerializationOptions $options = null): array
    {
        $options ??= new SerializationOptions();

        if ($options->strict) {
            $errors = array_values(array_filter(
                $this->validator->validate($resource),
                static fn (Violation $v): bool => $v->isError(),
            ));
            if ($errors !== []) {
                throw new InvalidResourceException($errors);
            }
        }

        $this->usedContexts = [];
        if ($resource instanceof SearchResponse) {
            $data = $this->searchResponse($resource, $options);

            return $options->includeContext ? ['@context' => SearchResponse::CONTEXT] + $data : $data;
        }
        $data = $this->resource($resource, $options);
        if ($options->includeContext) {
            $data = ['@context' => $this->contexts->contextFor($resource, $this->usedContexts)] + $data;
        }

        return $data;
    }

    /**
     * A Content Search 2.0 response: an AnnotationPage of results, `partOf` the collection of all
     * pages, and the matches as contextualizing annotations in one embedded page. `items` is
     * always written, so no results is `items: []`.
     *
     * @return array<string, mixed>
     */
    private function searchResponse(SearchResponse $response, SerializationOptions $options): array
    {
        $page = static fn (?string $id): ?array => $id === null ? null : ['id' => $id, 'type' => 'AnnotationPage'];
        $collection = $response->getCollectionId();
        $matches = array_map(static fn (array $match): array => [
            'id' => $match['id'],
            'type' => 'Annotation',
            'motivation' => Motivation::Contextualizing->value,
            'target' => [
                'type' => 'SpecificResource',
                'source' => $match['source'],
                // An array, as in the specification's examples, even for one selector.
                'selector' => array_map(static fn (TextQuoteSelector $s): array => $s->toArray(), $match['selectors']),
            ],
        ], $response->getMatches());

        return self::compact([
            'id' => $response->getId(),
            'type' => 'AnnotationPage',
            'startIndex' => $response->getStartIndex(),
            'partOf' => $collection === null ? null : [
                'id' => $collection,
                'type' => 'AnnotationCollection',
                'total' => $response->getTotal(),
                'first' => $page($response->getFirst()),
                'last' => $page($response->getLast()),
            ],
            'next' => $page($response->getNext()),
            'prev' => $page($response->getPrev()),
            'items' => array_map(fn (Annotation $a): array => $this->annotation($a, $options), $response->getResults()),
            'annotations' => $matches === [] ? null : [['type' => 'AnnotationPage', 'items' => $matches]],
        ], ['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private function resource(Resource $resource, SerializationOptions $options): array
    {
        return match (true) {
            $resource instanceof Collection => $this->collection($resource, $options),
            $resource instanceof Manifest => $this->manifest($resource, $options),
            $resource instanceof Canvas => $this->canvas($resource, $options),
            $resource instanceof Range => $this->range($resource, $options),
            $resource instanceof AnnotationCollection => $this->annotationCollection($resource, $options),
            $resource instanceof AnnotationPage => $this->annotationPage($resource, $options),
            $resource instanceof Annotation => $this->annotation($resource, $options),
            $resource instanceof ContentResource => $this->content($resource, $options),
            default => throw new InvalidArgumentException(sprintf('Serialising %s is not supported', $resource::class)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function collection(Collection $collection, SerializationOptions $options): array
    {
        return self::compact([
            ...$this->descriptive($collection),
            'navDate' => $collection->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($collection->getNavPlace()),
            'viewingDirection' => $collection->getViewingDirection()?->value,
            ...$this->linking($collection, $options),
            'services' => array_map($this->service(...), $collection->getTopLevelServices()),
            'placeholderCanvas' => $this->optionalCanvas($collection->getPlaceholderCanvas(), $options),
            'accompanyingCanvas' => $this->optionalCanvas($collection->getAccompanyingCanvas(), $options),
            'items' => array_map(fn (Manifest|Collection|ManifestReference $m): array => $this->member($m, $options), $collection->getItems()),
            'annotations' => $this->annotations($collection, $options),
            ...$collection->getExtra(),
        ]);
    }

    /**
     * A Collection member in reduced form.
     *
     * @return array<string, mixed>
     */
    private function member(Manifest|Collection|ManifestReference $member, SerializationOptions $options): array
    {
        return self::compact([
            'id' => $member->getId(),
            'type' => $member->getType(),
            'label' => self::languageMap($member->getLabel()),
            'thumbnail' => array_map(fn (ContentResource $t): array => $this->content($t, $options), $member->getThumbnails()),
            'navDate' => $member->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($member->getNavPlace()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(Manifest $manifest, SerializationOptions $options): array
    {
        $start = $manifest->getStart();

        return self::compact([
            ...$this->descriptive($manifest),
            'navDate' => $manifest->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($manifest->getNavPlace()),
            'viewingDirection' => $manifest->getViewingDirection()?->value,
            ...$this->linking($manifest, $options),
            'start' => match (true) {
                $start === null => null,
                $start instanceof SpecificResource => $this->specificResource($start, $options),
                default => ['id' => $start, 'type' => 'Canvas'],
            },
            'services' => array_map($this->service(...), $manifest->getTopLevelServices()),
            'placeholderCanvas' => $this->optionalCanvas($manifest->getPlaceholderCanvas(), $options),
            'accompanyingCanvas' => $this->optionalCanvas($manifest->getAccompanyingCanvas(), $options),
            'items' => array_map(fn (Canvas $c): array => $this->canvas($c, $options), $manifest->getItems()),
            'structures' => array_map(fn (Range $r): array => $this->range($r, $options), $manifest->getStructures()),
            'annotations' => $this->annotations($manifest, $options),
            ...$manifest->getExtra(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function range(Range $range, SerializationOptions $options): array
    {
        return self::compact([
            ...$this->descriptive($range),
            ...$this->linking($range, $options),
            // Sub-ranges are embedded; canvases are written as references.
            'items' => array_map(
                fn (Range|CanvasSegment|SpecificResource $item): array => match (true) {
                    $item instanceof Range => $this->range($item, $options),
                    $item instanceof SpecificResource => $this->specificResource($item, $options),
                    default => ['id' => $item->getId(), 'type' => 'Canvas'],
                },
                $range->getItems(),
            ),
            'annotations' => $this->annotations($range, $options),
            ...$range->getExtra(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function canvas(Canvas $canvas, SerializationOptions $options): array
    {
        return self::compact([
            ...$this->descriptive($canvas),
            'width' => $canvas->getWidth(),
            'height' => $canvas->getHeight(),
            'duration' => $canvas->getDuration(),
            'navDate' => $canvas->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($canvas->getNavPlace()),
            ...$this->linking($canvas, $options),
            'placeholderCanvas' => $this->optionalCanvas($canvas->getPlaceholderCanvas(), $options),
            'accompanyingCanvas' => $this->optionalCanvas($canvas->getAccompanyingCanvas(), $options),
            // Painting pages are always embedded. `items` is written even when empty, e.g. for a
            // page that is missing (IIIF Cookbook recipe 0283).
            'items' => array_map(fn (AnnotationPage $p): array => $this->annotationPage($p, $options), $canvas->getItems()),
            'annotations' => $this->annotations($canvas, $options),
            ...$canvas->getExtra(),
        ], keep: ['items']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function optionalCanvas(?Canvas $canvas, SerializationOptions $options): ?array
    {
        return $canvas === null ? null : $this->canvas($canvas, $options);
    }

    /**
     * @return array<string, mixed>
     */
    private function annotationPage(AnnotationPage $page, SerializationOptions $options): array
    {
        $collection = $page->getAnnotationCollection();
        $linking = $this->linking($page, $options);
        if ($collection !== null) {
            $linking['partOf'] = [$this->annotationCollection($collection, $options), ...$linking['partOf']];
        }

        return self::compact([
            ...$this->descriptive($page),
            ...$linking,
            'startIndex' => $page->getStartIndex(),
            'next' => $page->getNext(),
            'prev' => $page->getPrev(),
            'items' => array_map(fn (Annotation $a): array => $this->annotation($a, $options), $page->getItems()),
            ...$page->getExtra(),
        ], keep: ['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private function annotationCollection(AnnotationCollection $collection, SerializationOptions $options): array
    {
        return self::compact([
            ...$this->descriptive($collection),
            'total' => $collection->getTotal(),
            'first' => $collection->getFirst(),
            'last' => $collection->getLast(),
            ...$this->linking($collection, $options),
            ...$collection->getExtra(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function annotation(Annotation $annotation, SerializationOptions $options): array
    {
        $motivations = array_map(self::motivation(...), $annotation->getMotivations());
        $bodies = array_map(fn (Body $b): array => $this->body($b, $options), $annotation->getBodies());
        $targets = array_map(
            fn (Canvas|SpecificResource|Reference|string $t): string|array => match (true) {
                $t instanceof Canvas => $t->getId(),
                $t instanceof SpecificResource => $this->specificResource($t, $options),
                $t instanceof Reference => self::reference($t),
                default => $t,
            },
            $annotation->getTargets(),
        );
        $stylesheet = $annotation->getStylesheet();
        $creator = $annotation->getCreator();

        return self::compact([
            ...$this->descriptive($annotation),
            'motivation' => self::oneOrMany($motivations),
            'schema:creativeWorkStatus' => $annotation->getStatus(),
            'timeMode' => $annotation->getTimeMode()?->value,
            'created' => $annotation->getCreated()?->format('Y-m-d\TH:i:s\Z'),
            'modified' => $annotation->getModified()?->format('Y-m-d\TH:i:s\Z'),
            'creator' => $creator instanceof CreatorAgent
                ? self::compact(['id' => $creator->id, 'type' => 'Person', 'name' => $creator->name])
                : $creator,
            'generator' => self::software($annotation->getGenerator()),
            'stylesheet' => $stylesheet !== null && $annotation->isStylesheetInline() ? ['type' => 'CssStylesheet', 'value' => $stylesheet] : $stylesheet,
            'body' => self::oneOrMany($bodies),
            'target' => self::oneOrMany($targets),
            ...$this->linking($annotation, $options),
            ...$annotation->getExtra(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Body $body, SerializationOptions $options): array
    {
        return match (true) {
            $body instanceof ContentResource => $this->content($body, $options),
            $body instanceof Choice => [
                'type' => 'Choice',
                'items' => array_map(
                    fn (ContentResource|TextualBody $c): array => $c instanceof TextualBody ? self::textualBody($c) : $this->content($c, $options),
                    $body->getItems(),
                ),
            ],
            $body instanceof TextualBody => self::textualBody($body),
            $body instanceof SpecificResource => $this->specificResource($body, $options),
            $body instanceof Feature => $this->feature($body),
            default => throw new InvalidArgumentException(sprintf('Serialising a %s body is not supported', $body::class)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function textualBody(TextualBody $body): array
    {
        $purpose = $body->getPurpose();

        return self::compact([
            'id' => $body->getId(),
            'type' => 'TextualBody',
            'purpose' => $purpose === null ? null : self::motivation($purpose),
            'language' => $body->getLanguage(),
            'format' => $body->getFormat(),
            'value' => $body->getValue(),
            'generator' => self::software($body->getGenerator()),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function software(?Software $software): ?array
    {
        return $software === null ? null : self::compact([
            'id' => $software->getId(),
            'type' => 'Software',
            'name' => $software->getName(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function specificResource(SpecificResource $resource, SerializationOptions $options): array
    {
        $source = $resource->getSource();
        $purpose = $resource->getPurpose();

        return self::compact([
            'id' => $resource->getId(),
            'type' => 'SpecificResource',
            'purpose' => $purpose === null ? null : self::motivation($purpose),
            'styleClass' => $resource->getStyleClass(),
            'source' => match (true) {
                $source instanceof Reference => self::reference($source),
                $source instanceof TextualBody => self::textualBody($source),
                $source instanceof ContentResource => $this->content($source, $options),
                default => $source,
            },
            'selector' => self::oneOrMany(array_map(static fn (Selector $s): array => $s->toArray(), $resource->getSelectors())),
            'label' => self::languageMap($resource->getLabel()),
            'generator' => self::software($resource->getGenerator()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function feature(Feature $feature): array
    {
        $this->usedContexts[] = ContextRegistry::GEOJSON;

        return $feature->toArray();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function navPlace(?NavPlace $navPlace): ?array
    {
        if ($navPlace === null) {
            return null;
        }
        $this->usedContexts[] = ContextRegistry::NAVPLACE;

        return $navPlace->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private static function reference(Reference $reference): array
    {
        return self::compact([
            'id' => $reference->id,
            'type' => $reference->type,
            'partOf' => array_map(self::linked(...), $reference->getPartOf()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function content(ContentResource $content, SerializationOptions $options): array
    {
        return self::compact([
            ...$this->descriptive($content),
            'format' => $content->getFormat(),
            'language' => self::oneOrMany($content->getLanguages()),
            'width' => $content instanceof Spatial ? $content->getWidth() : null,
            'height' => $content instanceof Spatial ? $content->getHeight() : null,
            'duration' => $content instanceof Temporal ? $content->getDuration() : null,
            'profile' => $content->getProfile(),
            ...$this->linking($content, $options),
            'annotations' => $this->annotations($content, $options),
            ...$content->getExtra(),
        ]);
    }

    /**
     * id, type and the descriptive and rights properties.
     *
     * @return array<string, mixed>
     */
    private function descriptive(Resource $resource): array
    {
        $statement = $resource->getRequiredStatement();

        return [
            'id' => $resource->getId(),
            'type' => $resource->getType(),
            'label' => self::languageMap($resource->getLabel()),
            'summary' => self::languageMap($resource->getSummary()),
            'metadata' => self::metadata($resource->getMetadata()),
            'requiredStatement' => $statement === null ? null : self::pair($statement->getLabel(), $statement->getValue()),
            'rights' => $resource->getRights()?->__toString(),
            'provider' => array_map($this->agent(...), $resource->getProviders()),
        ];
    }

    /**
     * thumbnail and the linking and behaviour properties.
     *
     * @return array{thumbnail: list<array<string, mixed>>, homepage: list<array<string, mixed>>, seeAlso: list<array<string, mixed>>, rendering: list<array<string, mixed>>, service: list<array<string, mixed>>, partOf: list<array<string, mixed>>, behavior: list<string>}
     */
    private function linking(Resource $resource, SerializationOptions $options): array
    {
        return [
            'thumbnail' => array_map(fn (ContentResource $t): array => $this->content($t, $options), $resource->getThumbnails()),
            'homepage' => array_map(self::linked(...), $resource->getHomepages()),
            'seeAlso' => array_map(self::linked(...), $resource->getSeeAlso()),
            'rendering' => array_map(self::linked(...), $resource->getRenderings()),
            'service' => array_map($this->service(...), $resource->getServices()),
            'partOf' => array_map(self::linked(...), $resource->getPartOf()),
            'behavior' => array_map(static fn ($b): string => $b->value, $resource->getBehaviors()),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function annotations(Resource $resource, SerializationOptions $options): array
    {
        $pages = [];
        foreach ($resource->getAnnotationPages() as $page) {
            $id = $page->getId();
            $pages[] = (($page->getEmbedding() ?? $options->embedAnnotations) || $id === null)
                ? $this->annotationPage($page, $options)
                : ['id' => $id, 'type' => 'AnnotationPage'];
        }

        return $pages;
    }

    /**
     * @return array<string, mixed>
     */
    private function agent(Agent $agent): array
    {
        return self::compact([
            'id' => $agent->getId(),
            'type' => 'Agent',
            'label' => self::languageMap($agent->getLabel()),
            'homepage' => array_map(self::linked(...), $agent->getHomepages()),
            'logo' => array_map(fn (ContentResource $l): array => $this->content($l, new SerializationOptions()), $agent->getLogos()),
            'seeAlso' => array_map(self::linked(...), $agent->getSeeAlso()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function service(Service $service): array
    {
        $data = match (true) {
            // Image API 2 uses JSON-LD keywords and a profile URI.
            $service instanceof ImageService2 => ['@id' => $service->getId(), '@type' => 'ImageService2', 'profile' => $service->getProfileUri()],
            $service instanceof ImageService => ['id' => $service->getId(), 'type' => $service->getType(), 'profile' => $service->getProfile()],
            $service instanceof GenericService => ['id' => $service->getId(), 'type' => $service->getType(), 'profile' => $service->getProfile()],
            default => ['id' => $service->getId(), 'type' => $service->getType()],
        };

        if ($service instanceof ImageService) {
            $data += [
                'protocol' => $service->getProtocol(),
                'width' => $service->getWidth(),
                'height' => $service->getHeight(),
                'sizes' => $service->getSizes(),
                'tiles' => array_map(static fn (array $t): array => self::compact($t), $service->getTiles()),
                'maxWidth' => $service->getMaxWidth(),
                'maxHeight' => $service->getMaxHeight(),
                'maxArea' => $service->getMaxArea(),
                'extraFormats' => $service->getExtraFormats(),
                'extraQualities' => $service->getExtraQualities(),
                'extraFeatures' => $service->getExtraFeatures(),
            ];
        }
        $data['service'] = array_map($this->service(...), $service->getServices());
        if ($service instanceof AbstractService) {
            $data = [...$data, ...$service->getExtra()];
        }

        return self::compact($data);
    }

    /**
     * @return array<string, mixed>
     */
    private static function linked(LinkedResource $link): array
    {
        return self::compact([
            'id' => $link->id,
            'type' => $link->type,
            'label' => self::languageMap($link->label),
            'format' => $link->format,
            'language' => $link->languages,
            'profile' => $link->profile,
        ]);
    }

    private static function motivation(Motivation|string $motivation): string
    {
        return $motivation instanceof Motivation ? $motivation->value : $motivation;
    }

    /**
     * @param list<MetadataEntry> $entries
     *
     * @return list<array{label: array<string, list<string>>, value: array<string, list<string>>}>
     */
    private static function metadata(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $pair = self::pair($entry->getLabel(), $entry->getValue());
            if ($pair !== null) {
                $out[] = $pair;
            }
        }

        return $out;
    }

    /**
     * @return array{label: array<string, list<string>>, value: array<string, list<string>>}|null null if either side is empty
     */
    private static function pair(LanguageMap $label, LanguageMap $value): ?array
    {
        if ($label->isEmpty() || $value->isEmpty()) {
            return null;
        }

        return ['label' => $label->toArray(), 'value' => $value->toArray()];
    }

    /**
     * @return array<string, list<string>>|null
     */
    private static function languageMap(?LanguageMap $map): ?array
    {
        return $map === null || $map->isEmpty() ? null : $map->toArray();
    }

    /**
     * @param list<mixed> $values
     */
    private static function oneOrMany(array $values): mixed
    {
        return match (count($values)) {
            0 => null,
            1 => $values[0],
            default => $values,
        };
    }

    /**
     * Drops null and empty-array values, except the keys in $keep.
     *
     * @param array<string, mixed> $data
     * @param list<string> $keep
     *
     * @return array<string, mixed>
     */
    private static function compact(array $data, array $keep = []): array
    {
        return array_filter(
            $data,
            static fn (mixed $v, string $k): bool => ($v !== null && $v !== []) || in_array($k, $keep, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
