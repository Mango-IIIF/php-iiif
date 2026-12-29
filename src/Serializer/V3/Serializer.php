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

        /** @var list<string|array<string, string>> $usedContexts */
        $usedContexts = [];
        if ($resource instanceof SearchResponse) {
            $data = $this->searchResponse($resource, $options, $usedContexts);

            return $options->includeContext ? ['@context' => SearchResponse::CONTEXT] + $data : $data;
        }
        $data = $this->resource($resource, $options, $usedContexts);
        if ($options->includeContext) {
            $data = ['@context' => $this->contexts->contextFor($resource, $usedContexts)] + $data;
        }

        return $data;
    }

    /**
     * A Content Search 2.0 response: an AnnotationPage of results, `partOf` the collection of all
     * pages, and the matches as contextualizing annotations in one embedded page. `items` is
     * always written, so no results is `items: []`.
     *
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function searchResponse(SearchResponse $response, SerializationOptions $options, array &$usedContexts): array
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

        $items = [];
        foreach ($response->getResults() as $a) {
            $items[] = $this->annotation($a, $options, $usedContexts);
        }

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
            'items' => $items,
            'annotations' => $matches === [] ? null : [['type' => 'AnnotationPage', 'items' => $matches]],
        ], ['items']);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function resource(Resource $resource, SerializationOptions $options, array &$usedContexts): array
    {
        return match (true) {
            $resource instanceof Collection => $this->collection($resource, $options, $usedContexts),
            $resource instanceof Manifest => $this->manifest($resource, $options, $usedContexts),
            $resource instanceof Canvas => $this->canvas($resource, $options, $usedContexts),
            $resource instanceof Range => $this->range($resource, $options, $usedContexts),
            $resource instanceof AnnotationCollection => $this->annotationCollection($resource, $options, $usedContexts),
            $resource instanceof AnnotationPage => $this->annotationPage($resource, $options, $usedContexts),
            $resource instanceof Annotation => $this->annotation($resource, $options, $usedContexts),
            $resource instanceof ContentResource => $this->content($resource, $options, $usedContexts),
            default => throw new InvalidArgumentException(sprintf('Serialising %s is not supported', $resource::class)),
        };
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function collection(Collection $collection, SerializationOptions $options, array &$usedContexts): array
    {
        $items = [];
        foreach ($collection->getItems() as $m) {
            $items[] = $this->member($m, $options, $usedContexts);
        }

        return self::compact([
            ...$this->descriptive($collection, $options, $usedContexts),
            'navDate' => $collection->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($collection->getNavPlace(), $usedContexts),
            'viewingDirection' => $collection->getViewingDirection()?->value,
            ...$this->linking($collection, $options, $usedContexts),
            'services' => array_map($this->service(...), $collection->getTopLevelServices()),
            'placeholderCanvas' => $this->optionalCanvas($collection->getPlaceholderCanvas(), $options, $usedContexts),
            'accompanyingCanvas' => $this->optionalCanvas($collection->getAccompanyingCanvas(), $options, $usedContexts),
            'items' => $items,
            'annotations' => $this->annotations($collection, $options, $usedContexts),
            ...$collection->getExtra(),
        ]);
    }

    /**
     * A Collection member in reduced form.
     *
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function member(Manifest|Collection|ManifestReference $member, SerializationOptions $options, array &$usedContexts): array
    {
        $thumbnails = [];
        foreach ($member->getThumbnails() as $t) {
            $thumbnails[] = $this->content($t, $options, $usedContexts);
        }

        return self::compact([
            'id' => $member->getId(),
            'type' => $member->getType(),
            'label' => self::languageMap($member->getLabel()),
            'thumbnail' => $thumbnails,
            'navDate' => $member->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($member->getNavPlace(), $usedContexts),
        ]);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function manifest(Manifest $manifest, SerializationOptions $options, array &$usedContexts): array
    {
        $start = $manifest->getStart();
        $canvases = [];
        foreach ($manifest->getItems() as $c) {
            $canvases[] = $this->canvas($c, $options, $usedContexts);
        }
        $structures = [];
        foreach ($manifest->getStructures() as $r) {
            $structures[] = $this->range($r, $options, $usedContexts);
        }

        return self::compact([
            ...$this->descriptive($manifest, $options, $usedContexts),
            'navDate' => $manifest->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($manifest->getNavPlace(), $usedContexts),
            'viewingDirection' => $manifest->getViewingDirection()?->value,
            ...$this->linking($manifest, $options, $usedContexts),
            'start' => match (true) {
                $start === null => null,
                $start instanceof SpecificResource => $this->specificResource($start, $options, $usedContexts),
                default => ['id' => $start, 'type' => 'Canvas'],
            },
            'services' => array_map($this->service(...), $manifest->getTopLevelServices()),
            'placeholderCanvas' => $this->optionalCanvas($manifest->getPlaceholderCanvas(), $options, $usedContexts),
            'accompanyingCanvas' => $this->optionalCanvas($manifest->getAccompanyingCanvas(), $options, $usedContexts),
            'items' => $canvases,
            'structures' => $structures,
            'annotations' => $this->annotations($manifest, $options, $usedContexts),
            ...$manifest->getExtra(),
        ]);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function range(Range $range, SerializationOptions $options, array &$usedContexts): array
    {
        $start = $range->getStart();
        $supplementary = $range->getSupplementary();
        $items = [];
        foreach ($range->getItems() as $item) {
            $items[] = match (true) {
                $item instanceof Range => $this->range($item, $options, $usedContexts),
                $item instanceof SpecificResource => $this->specificResource($item, $options, $usedContexts),
                default => ['id' => $item->getId(), 'type' => 'Canvas'],
            };
        }

        return self::compact([
            ...$this->descriptive($range, $options, $usedContexts),
            'navDate' => $range->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($range->getNavPlace(), $usedContexts),
            'viewingDirection' => $range->getViewingDirection()?->value,
            ...$this->linking($range, $options, $usedContexts),
            'start' => match (true) {
                $start === null => null,
                $start instanceof SpecificResource => $this->specificResource($start, $options, $usedContexts),
                default => ['id' => $start, 'type' => 'Canvas'],
            },
            'supplementary' => $supplementary === null ? null : ['id' => $supplementary->getId(), 'type' => 'AnnotationCollection'],
            'placeholderCanvas' => $this->optionalCanvas($range->getPlaceholderCanvas(), $options, $usedContexts),
            'accompanyingCanvas' => $this->optionalCanvas($range->getAccompanyingCanvas(), $options, $usedContexts),
            // Sub-ranges are embedded; canvases are written as references.
            'items' => $items,
            'annotations' => $this->annotations($range, $options, $usedContexts),
            ...$range->getExtra(),
        ]);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function canvas(Canvas $canvas, SerializationOptions $options, array &$usedContexts): array
    {
        $items = [];
        foreach ($canvas->getItems() as $p) {
            $items[] = $this->annotationPage($p, $options, $usedContexts);
        }

        return self::compact([
            ...$this->descriptive($canvas, $options, $usedContexts),
            'width' => $canvas->getWidth(),
            'height' => $canvas->getHeight(),
            'duration' => $canvas->getDuration(),
            'navDate' => $canvas->getNavDate()?->__toString(),
            'navPlace' => $this->navPlace($canvas->getNavPlace(), $usedContexts),
            ...$this->linking($canvas, $options, $usedContexts),
            'placeholderCanvas' => $this->optionalCanvas($canvas->getPlaceholderCanvas(), $options, $usedContexts),
            'accompanyingCanvas' => $this->optionalCanvas($canvas->getAccompanyingCanvas(), $options, $usedContexts),
            // Painting pages are always embedded. `items` is written even when empty, e.g. for a
            // page that is missing (IIIF Cookbook recipe 0283).
            'items' => $items,
            'annotations' => $this->annotations($canvas, $options, $usedContexts),
            ...$canvas->getExtra(),
        ], keep: ['items']);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>|null
     */
    private function optionalCanvas(?Canvas $canvas, SerializationOptions $options, array &$usedContexts): ?array
    {
        return $canvas === null ? null : $this->canvas($canvas, $options, $usedContexts);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function annotationPage(AnnotationPage $page, SerializationOptions $options, array &$usedContexts): array
    {
        $collection = $page->getAnnotationCollection();
        $linking = $this->linking($page, $options, $usedContexts);
        if ($collection !== null) {
            $linking['partOf'] = [$this->annotationCollection($collection, $options, $usedContexts), ...$linking['partOf']];
        }
        $items = [];
        foreach ($page->getItems() as $a) {
            $items[] = $this->annotation($a, $options, $usedContexts);
        }

        return self::compact([
            ...$this->descriptive($page, $options, $usedContexts),
            ...$linking,
            'startIndex' => $page->getStartIndex(),
            'next' => $page->getNext(),
            'prev' => $page->getPrev(),
            'items' => $items,
            ...$page->getExtra(),
        ], keep: ['items']);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function annotationCollection(AnnotationCollection $collection, SerializationOptions $options, array &$usedContexts): array
    {
        return self::compact([
            ...$this->descriptive($collection, $options, $usedContexts),
            'total' => $collection->getTotal(),
            'first' => $collection->getFirst(),
            'last' => $collection->getLast(),
            ...$this->linking($collection, $options, $usedContexts),
            ...$collection->getExtra(),
        ]);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function annotation(Annotation $annotation, SerializationOptions $options, array &$usedContexts): array
    {
        $motivations = array_map(self::motivation(...), $annotation->getMotivations());
        $bodies = [];
        foreach ($annotation->getBodies() as $b) {
            $bodies[] = $this->body($b, $options, $usedContexts);
        }
        $targets = [];
        foreach ($annotation->getTargets() as $t) {
            $targets[] = match (true) {
                $t instanceof Canvas => $t->getId(),
                $t instanceof SpecificResource => $this->specificResource($t, $options, $usedContexts),
                $t instanceof Reference => self::reference($t),
                default => $t,
            };
        }
        $stylesheet = $annotation->getStylesheet();
        $creator = $annotation->getCreator();
        $status = $annotation->getStatus();
        if ($status !== null) {
            $usedContexts[] = ContextRegistry::SCHEMA;
        }

        return self::compact([
            ...$this->descriptive($annotation, $options, $usedContexts),
            'motivation' => self::oneOrMany($motivations),
            'schema:creativeWorkStatus' => $status,
            'timeMode' => $annotation->getTimeMode()?->value,
            'created' => $annotation->getCreated()?->format('Y-m-d\TH:i:s\Z'),
            'modified' => $annotation->getModified()?->format('Y-m-d\TH:i:s\Z'),
            'creator' => $creator instanceof CreatorAgent
                ? self::compact(['id' => $creator->id, 'type' => 'Person', 'name' => $creator->name])
                : $creator,
            'generator' => self::software($annotation->getGenerator()),
            'canonical' => $annotation->getCanonical(),
            'via' => self::oneOrMany($annotation->getVia()),
            'stylesheet' => $stylesheet !== null && $annotation->isStylesheetInline() ? ['type' => 'CssStylesheet', 'value' => $stylesheet] : $stylesheet,
            'body' => self::oneOrMany($bodies),
            'bodyValue' => $annotation->getBodyValue(),
            'target' => self::oneOrMany($targets),
            ...$this->linking($annotation, $options, $usedContexts),
            ...$annotation->getExtra(),
        ]);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function body(Body $body, SerializationOptions $options, array &$usedContexts): array
    {
        if ($body instanceof Choice) {
            $items = [];
            foreach ($body->getItems() as $c) {
                $items[] = $c instanceof TextualBody ? self::textualBody($c) : $this->content($c, $options, $usedContexts);
            }

            return ['type' => 'Choice', 'items' => $items];
        }

        return match (true) {
            $body instanceof ContentResource => $this->content($body, $options, $usedContexts),
            $body instanceof TextualBody => self::textualBody($body),
            $body instanceof SpecificResource => $this->specificResource($body, $options, $usedContexts),
            $body instanceof Feature => $this->feature($body, $usedContexts),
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
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function specificResource(SpecificResource $resource, SerializationOptions $options, array &$usedContexts): array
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
                $source instanceof ContentResource => $this->content($source, $options, $usedContexts),
                default => $source,
            },
            'selector' => self::oneOrMany(array_map(static fn (Selector $s): array => $s->toArray(), $resource->getSelectors())),
            'label' => self::languageMap($resource->getLabel()),
            'generator' => self::software($resource->getGenerator()),
        ]);
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function feature(Feature $feature, array &$usedContexts): array
    {
        $usedContexts[] = ContextRegistry::GEOJSON;

        return $feature->toArray();
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>|null
     */
    private function navPlace(?NavPlace $navPlace, array &$usedContexts): ?array
    {
        if ($navPlace === null) {
            return null;
        }
        $usedContexts[] = ContextRegistry::NAVPLACE;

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
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function content(ContentResource $content, SerializationOptions $options, array &$usedContexts): array
    {
        return self::compact([
            ...$this->descriptive($content, $options, $usedContexts),
            'format' => $content->getFormat(),
            'language' => self::oneOrMany($content->getLanguages()),
            'width' => $content instanceof Spatial ? $content->getWidth() : null,
            'height' => $content instanceof Spatial ? $content->getHeight() : null,
            'duration' => $content instanceof Temporal ? $content->getDuration() : null,
            'profile' => $content->getProfile(),
            ...$this->linking($content, $options, $usedContexts),
            'annotations' => $this->annotations($content, $options, $usedContexts),
            ...$content->getExtra(),
        ]);
    }

    /**
     * id, type and the descriptive and rights properties.
     *
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function descriptive(Resource $resource, SerializationOptions $options, array &$usedContexts): array
    {
        $statement = $resource->getRequiredStatement();
        $providers = [];
        foreach ($resource->getProviders() as $agent) {
            $providers[] = $this->agent($agent, $options, $usedContexts);
        }

        return [
            'id' => $resource->getId(),
            'type' => $resource->getType(),
            'label' => self::languageMap($resource->getLabel()),
            'summary' => self::languageMap($resource->getSummary()),
            'metadata' => self::metadata($resource->getMetadata()),
            'requiredStatement' => $statement === null ? null : self::pair($statement->getLabel(), $statement->getValue()),
            'rights' => $resource->getRights()?->__toString(),
            'provider' => $providers,
        ];
    }

    /**
     * thumbnail and the linking and behaviour properties.
     *
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array{thumbnail: list<array<string, mixed>>, homepage: list<array<string, mixed>>, seeAlso: list<array<string, mixed>>, rendering: list<array<string, mixed>>, service: list<array<string, mixed>>, partOf: list<array<string, mixed>>, behavior: list<string>}
     */
    private function linking(Resource $resource, SerializationOptions $options, array &$usedContexts): array
    {
        $thumbnails = [];
        foreach ($resource->getThumbnails() as $t) {
            $thumbnails[] = $this->content($t, $options, $usedContexts);
        }

        return [
            'thumbnail' => $thumbnails,
            'homepage' => array_map(self::linked(...), $resource->getHomepages()),
            'seeAlso' => array_map(self::linked(...), $resource->getSeeAlso()),
            'rendering' => array_map(self::linked(...), $resource->getRenderings()),
            'service' => array_map($this->service(...), $resource->getServices()),
            'partOf' => array_map(self::linked(...), $resource->getPartOf()),
            'behavior' => array_map(static fn ($b): string => $b->value, $resource->getBehaviors()),
        ];
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return list<array<string, mixed>>
     */
    private function annotations(Resource $resource, SerializationOptions $options, array &$usedContexts): array
    {
        $pages = [];
        foreach ($resource->getAnnotationPages() as $page) {
            $id = $page->getId();
            $pages[] = (($page->getEmbedding() ?? $options->embedAnnotations) || $id === null)
                ? $this->annotationPage($page, $options, $usedContexts)
                : ['id' => $id, 'type' => 'AnnotationPage'];
        }

        return $pages;
    }

    /**
     * @param list<string|array<string, string>> $usedContexts
     *
     * @return array<string, mixed>
     */
    private function agent(Agent $agent, SerializationOptions $options, array &$usedContexts): array
    {
        $logos = [];
        foreach ($agent->getLogos() as $l) {
            $logos[] = $this->content($l, $options, $usedContexts);
        }

        return self::compact([
            'id' => $agent->getId(),
            'type' => 'Agent',
            'label' => self::languageMap($agent->getLabel()),
            'homepage' => array_map(self::linked(...), $agent->getHomepages()),
            'logo' => $logos,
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
            $service instanceof ImageService, $service instanceof GenericService => ['id' => $service->getId(), 'type' => $service->getType(), 'profile' => $service->getProfile()],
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
        return array_values(array_filter(array_map(
            static fn (MetadataEntry $entry): ?array => self::pair($entry->getLabel(), $entry->getValue()),
            $entries,
        )));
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
