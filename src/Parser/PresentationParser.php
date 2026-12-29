<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Parser;

use Pcw\Iiif\Presentation\Annotation\Agent as CreatorAgent;
use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\CssSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\ImageApiSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\PointSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\RangeSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\Selector;
use Pcw\Iiif\Presentation\Annotation\Selector\SvgSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextPositionSelector;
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
use Pcw\Iiif\Presentation\Model\Content\Dataset;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Model3d;
use Pcw\Iiif\Presentation\Model\Content\Sound;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Content\UnsizedImage;
use Pcw\Iiif\Presentation\Model\Content\UnsizedVideo;
use Pcw\Iiif\Presentation\Model\Content\Video;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Model\Reference;
use Pcw\Iiif\Presentation\Model\Resource;
use Pcw\Iiif\Presentation\Model\Service\AutoCompleteService2;
use Pcw\Iiif\Presentation\Model\Service\GenericService;
use Pcw\Iiif\Presentation\Model\Service\ImageService;
use Pcw\Iiif\Presentation\Model\Service\ImageService2;
use Pcw\Iiif\Presentation\Model\Service\ImageService3;
use Pcw\Iiif\Presentation\Model\Service\SearchService2;
use Pcw\Iiif\Presentation\Model\Service\Service;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\Behavior;
use Pcw\Iiif\Presentation\Value\Feature;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;
use Pcw\Iiif\Presentation\Value\RequiredStatement;
use Pcw\Iiif\Presentation\Value\Rights;
use Pcw\Iiif\Presentation\Value\TimeMode;
use Pcw\Iiif\Presentation\Value\ViewingDirection;

/**
 * Parses IIIF Presentation API 3.0 JSON-LD into the typed PHP model hierarchy for inspection,
 * transformation, validation, and round-trip serialisation.
 *
 * Unknown/extension properties on resources and services are preserved via setExtra() so custom
 * metadata survives round-trips. Unlike PresentationInput, this parser handles full Manifests,
 * Canvases, painting/supplementing annotations, services, navPlace, and all IIIF 3.0 structures.
 */
final class PresentationParser
{
    /** @var list<string> */
    private const COMMON_KEYS = [
        '@context', 'id', 'type', 'label', 'summary', 'metadata', 'requiredStatement',
        'rights', 'provider', 'thumbnail', 'homepage', 'seeAlso', 'rendering', 'service',
        'partOf', 'behavior', 'annotations',
    ];

    /**
     * @param positive-int $maxBytes
     * @param int<4, 512> $maxDepth
     */
    public function __construct(
        private readonly int $maxBytes = 10_485_760,
        private readonly int $maxDepth = 128,
        private readonly Validator $validator = new Validator(),
    ) {
    }

    /**
     * Parses any IIIF Presentation 3.0 resource, dispatching on its `type`.
     *
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parse(string|array $input, bool $strict = false): Resource
    {
        $data = $this->decode($input);
        $type = $data['type'] ?? null;
        if (!is_string($type) || $type === '') {
            throw new InvalidResourceException([Violation::error('type', 'Resource must have a string "type"', 'parse-type')]);
        }

        $resource = match ($type) {
            'Manifest' => $this->manifest($data, ''),
            'Collection' => $this->collection($data, ''),
            'Canvas' => $this->canvas($data, ''),
            'Range' => $this->range($data, ''),
            'AnnotationPage' => $this->annotationPage($data, ''),
            'AnnotationCollection' => $this->annotationCollection($data, ''),
            'Annotation' => $this->annotation($data, ''),
            'Image', 'Video', 'Sound', 'Text', 'Dataset', 'Model' => $this->contentResource($data, ''),
            default => throw new InvalidResourceException([
                Violation::error('type', sprintf('Unsupported IIIF resource type "%s"', $type), 'parse-type'),
            ]),
        };

        $this->validateIfStrict($resource, $strict);

        return $resource;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parseManifest(string|array $input, bool $strict = false): Manifest
    {
        $data = $this->decode($input);
        $this->assertType($data, 'Manifest', '');
        $manifest = $this->manifest($data, '');
        $this->validateIfStrict($manifest, $strict);

        return $manifest;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parseCollection(string|array $input, bool $strict = false): Collection
    {
        $data = $this->decode($input);
        $this->assertType($data, 'Collection', '');
        $collection = $this->collection($data, '');
        $this->validateIfStrict($collection, $strict);

        return $collection;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parseRange(string|array $input, bool $strict = false): Range
    {
        $data = $this->decode($input);
        $this->assertType($data, 'Range', '');
        $range = $this->range($data, '');
        $this->validateIfStrict($range, $strict);

        return $range;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parseCanvas(string|array $input, bool $strict = false): Canvas
    {
        $data = $this->decode($input);
        $this->assertType($data, 'Canvas', '');
        $canvas = $this->canvas($data, '');
        $this->validateIfStrict($canvas, $strict);

        return $canvas;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parseAnnotationPage(string|array $input, bool $strict = false): AnnotationPage
    {
        $data = $this->decode($input);
        $this->assertType($data, 'AnnotationPage', '');
        $page = $this->annotationPage($data, '');
        $this->validateIfStrict($page, $strict);

        return $page;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @throws InvalidResourceException
     */
    public function parseAnnotation(string|array $input, bool $strict = false): Annotation
    {
        $data = $this->decode($input);
        $this->assertType($data, 'Annotation', '');
        $annotation = $this->annotation($data, '');
        $this->validateIfStrict($annotation, $strict);

        return $annotation;
    }

    /**
     * @param string|array<array-key, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function decode(string|array $input): array
    {
        if (is_string($input)) {
            if (strlen($input) > $this->maxBytes) {
                throw new InvalidResourceException([Violation::error('', 'Input exceeds the byte limit', 'parse-size')]);
            }
            try {
                $decoded = json_decode($input, true, $this->maxDepth, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new InvalidResourceException([Violation::error('', 'Invalid JSON: ' . $e->getMessage(), 'parse-json')]);
            }
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new InvalidResourceException([Violation::error('', 'Expected a JSON object', 'parse-shape')]);
            }
            /** @var array<string, mixed> $decoded */
            return $decoded;
        }

        if ($input !== [] && array_is_list($input)) {
            throw new InvalidResourceException([Violation::error('', 'Expected an associative array / JSON object', 'parse-shape')]);
        }

        /** @var array<string, mixed> $input */
        return $input;
    }

    private function validateIfStrict(Resource $resource, bool $strict): void
    {
        if (!$strict) {
            return;
        }
        $errors = array_values(array_filter(
            $this->validator->validate($resource),
            static fn (Violation $v): bool => $v->isError(),
        ));
        if ($errors !== []) {
            throw new InvalidResourceException($errors);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function manifest(array $data, string $path): Manifest
    {
        $manifest = Manifest::create($this->requireString($data, 'id', $path));
        $this->applyCommon($manifest, $data, $path);
        $this->applyNavigation($manifest, $data, $path);
        $this->applyViewingDirection($manifest, $data, $path);

        if (isset($data['start'])) {
            $manifest->setStart($this->parseStart($data['start'], self::join($path, 'start')));
        }
        if (isset($data['services'])) {
            foreach ($this->requireList($data['services'], self::join($path, 'services')) as $i => $service) {
                $manifest->addTopLevelService($this->service($this->requireObject($service, self::join($path, "services[$i]")), self::join($path, "services[$i]")));
            }
        }
        if (isset($data['items'])) {
            foreach ($this->requireList($data['items'], self::join($path, 'items')) as $i => $item) {
                $itemPath = self::join($path, "items[$i]");
                $obj = $this->requireObject($item, $itemPath);
                $this->assertType($obj, 'Canvas', $itemPath);
                $manifest->addItem($this->canvas($obj, $itemPath));
            }
        }
        if (isset($data['structures'])) {
            foreach ($this->requireList($data['structures'], self::join($path, 'structures')) as $i => $structure) {
                $rangePath = self::join($path, "structures[$i]");
                $obj = $this->requireObject($structure, $rangePath);
                $this->assertType($obj, 'Range', $rangePath);
                $manifest->addStructure($this->range($obj, $rangePath));
            }
        }

        $this->preserveExtra($manifest, $data, [
            ...self::COMMON_KEYS,
            'navDate', 'navPlace', 'viewingDirection', 'start', 'services',
            'placeholderCanvas', 'accompanyingCanvas', 'items', 'structures',
        ]);

        return $manifest;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function collection(array $data, string $path): Collection
    {
        $collection = Collection::create($this->requireString($data, 'id', $path));
        $this->applyCommon($collection, $data, $path);
        $this->applyNavigation($collection, $data, $path);
        $this->applyViewingDirection($collection, $data, $path);

        if (isset($data['services'])) {
            foreach ($this->requireList($data['services'], self::join($path, 'services')) as $i => $service) {
                $collection->addTopLevelService($this->service($this->requireObject($service, self::join($path, "services[$i]")), self::join($path, "services[$i]")));
            }
        }
        if (isset($data['items'])) {
            foreach ($this->requireList($data['items'], self::join($path, 'items')) as $i => $item) {
                $itemPath = self::join($path, "items[$i]");
                $obj = $this->requireObject($item, $itemPath);
                $memberType = $obj['type'] ?? null;
                if ($memberType !== 'Manifest' && $memberType !== 'Collection') {
                    $this->fail(self::join($itemPath, 'type'), 'Expected Manifest or Collection member');
                }
                if ($memberType === 'Collection' && array_key_exists('items', $obj)) {
                    $collection->addItem($this->collection($obj, $itemPath));
                } elseif ($memberType === 'Manifest' && array_key_exists('items', $obj)) {
                    $collection->addItem($this->manifest($obj, $itemPath));
                } else {
                    $ref = ManifestReference::create(
                        $this->requireString($obj, 'id', $itemPath),
                        isset($obj['label']) ? $this->languageMap($obj['label'], self::join($itemPath, 'label')) : null,
                        $memberType,
                    );
                    if (isset($obj['thumbnail'])) {
                        foreach ($this->requireList($obj['thumbnail'], self::join($itemPath, 'thumbnail')) as $t => $thumb) {
                            $thumbPath = self::join($itemPath, "thumbnail[$t]");
                            $ref->addThumbnail($this->contentResource($this->requireObject($thumb, $thumbPath), $thumbPath));
                        }
                    }
                    if (isset($obj['navDate'])) {
                        $ref->setNavDate($this->navDate($obj['navDate'], self::join($itemPath, 'navDate')));
                    }
                    if (isset($obj['navPlace'])) {
                        $ref->setNavPlace($this->navPlace($this->requireObject($obj['navPlace'], self::join($itemPath, 'navPlace')), self::join($itemPath, 'navPlace')));
                    }
                    $collection->addItem($ref);
                }
            }
        }

        $this->preserveExtra($collection, $data, [
            ...self::COMMON_KEYS,
            'navDate', 'navPlace', 'viewingDirection', 'services',
            'placeholderCanvas', 'accompanyingCanvas', 'items',
        ]);

        return $collection;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function canvas(array $data, string $path): Canvas
    {
        $id = $this->requireString($data, 'id', $path);
        $width = $this->optionalInt($data, 'width', $path);
        $height = $this->optionalInt($data, 'height', $path);
        $duration = $this->optionalFloat($data, 'duration', $path);

        try {
            $canvas = Canvas::create($id, $width, $height, $duration);
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }

        $this->applyCommon($canvas, $data, $path);
        $this->applyNavigation($canvas, $data, $path);

        if (isset($data['items'])) {
            foreach ($this->requireList($data['items'], self::join($path, 'items')) as $i => $pageData) {
                $pagePath = self::join($path, "items[$i]");
                $obj = $this->requireObject($pageData, $pagePath);
                $this->assertType($obj, 'AnnotationPage', $pagePath);
                $canvas->addPaintingPage($this->annotationPage($obj, $pagePath));
            }
        }

        $this->preserveExtra($canvas, $data, [
            ...self::COMMON_KEYS,
            'width', 'height', 'duration', 'navDate', 'navPlace',
            'placeholderCanvas', 'accompanyingCanvas', 'items',
        ]);

        return $canvas;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function range(array $data, string $path): Range
    {
        $range = Range::create($this->requireString($data, 'id', $path));
        $this->applyCommon($range, $data, $path);
        $this->applyNavigation($range, $data, $path);
        $this->applyViewingDirection($range, $data, $path);

        if (isset($data['start'])) {
            $range->setStart($this->parseStart($data['start'], self::join($path, 'start')));
        }
        if (isset($data['supplementary'])) {
            $suppPath = self::join($path, 'supplementary');
            $supp = $data['supplementary'];
            if (is_string($supp)) {
                $range->setSupplementary($supp);
            } else {
                $obj = $this->requireObject($supp, $suppPath);
                $range->setSupplementary($this->annotationCollection($obj, $suppPath));
            }
        }
        if (isset($data['items'])) {
            foreach ($this->requireList($data['items'], self::join($path, 'items')) as $i => $item) {
                $itemPath = self::join($path, "items[$i]");
                if (is_string($item)) {
                    $range->addItem($this->canvasSegment($item, $itemPath));
                    continue;
                }
                $obj = $this->requireObject($item, $itemPath);
                $itemType = $obj['type'] ?? null;
                if ($itemType === 'Range') {
                    $range->addItem($this->range($obj, $itemPath));
                } elseif ($itemType === 'SpecificResource') {
                    $range->addItem($this->specificResource($obj, $itemPath));
                } elseif ($itemType === 'Canvas') {
                    $range->addItem($this->canvasSegment($this->requireString($obj, 'id', $itemPath), $itemPath));
                } else {
                    $this->fail(self::join($itemPath, 'type'), 'Expected Range, Canvas, or SpecificResource');
                }
            }
        }

        $this->preserveExtra($range, $data, [
            ...self::COMMON_KEYS,
            'navDate', 'navPlace', 'viewingDirection', 'start', 'supplementary',
            'placeholderCanvas', 'accompanyingCanvas', 'items',
        ]);

        return $range;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function annotationPage(array $data, string $path): AnnotationPage
    {
        $id = $this->optionalString($data, 'id', $path);
        $page = AnnotationPage::create($id);
        $this->applyCommon($page, $data, $path);

        if (isset($data['startIndex'])) {
            $startIndex = $this->optionalInt($data, 'startIndex', $path);
            try {
                $page->setStartIndex($startIndex);
            } catch (InvalidArgumentException $e) {
                $this->fail(self::join($path, 'startIndex'), $e->getMessage());
            }
        }
        if (isset($data['next'])) {
            $page->setNext($this->pageLinkId($data['next'], self::join($path, 'next')));
        }
        if (isset($data['prev'])) {
            $page->setPrev($this->pageLinkId($data['prev'], self::join($path, 'prev')));
        }
        if (isset($data['items'])) {
            foreach ($this->requireList($data['items'], self::join($path, 'items')) as $i => $item) {
                $itemPath = self::join($path, "items[$i]");
                $obj = $this->requireObject($item, $itemPath);
                $this->assertType($obj, 'Annotation', $itemPath);
                $page->addItem($this->annotation($obj, $itemPath));
            }
        }

        $this->preserveExtra($page, $data, [
            ...self::COMMON_KEYS,
            'startIndex', 'next', 'prev', 'items',
        ]);

        return $page;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function annotationCollection(array $data, string $path): AnnotationCollection
    {
        $collection = AnnotationCollection::create($this->requireString($data, 'id', $path));
        $this->applyCommon($collection, $data, $path);

        if (isset($data['total'])) {
            $total = $this->optionalInt($data, 'total', $path);
            try {
                $collection->setTotal($total);
            } catch (InvalidArgumentException $e) {
                $this->fail(self::join($path, 'total'), $e->getMessage());
            }
        }
        if (isset($data['first'])) {
            $collection->setFirst($this->pageLinkId($data['first'], self::join($path, 'first')));
        }
        if (isset($data['last'])) {
            $collection->setLast($this->pageLinkId($data['last'], self::join($path, 'last')));
        }

        $this->preserveExtra($collection, $data, [
            ...self::COMMON_KEYS,
            'total', 'first', 'last',
        ]);

        return $collection;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function annotation(array $data, string $path): Annotation
    {
        $id = $this->requireString($data, 'id', $path);
        $motivations = self::asList($data['motivation'] ?? null);
        if ($motivations === [] || !is_string($motivations[0])) {
            $this->fail(self::join($path, 'motivation'), 'Annotation must have at least one string motivation');
        }
        $firstMotivation = Motivation::tryFrom($motivations[0]) ?? $motivations[0];
        $annotation = Annotation::create($id, $firstMotivation);
        for ($i = 1, $n = count($motivations); $i < $n; ++$i) {
            if (!is_string($motivations[$i])) {
                $this->fail(self::join($path, "motivation[$i]"), 'Motivation must be a string');
            }
            $annotation->addMotivation(Motivation::tryFrom($motivations[$i]) ?? $motivations[$i]);
        }

        $this->applyCommon($annotation, $data, $path);

        $status = $data['schema:creativeWorkStatus']
            ?? $data['http://schema.org/creativeWorkStatus']
            ?? $data['https://schema.org/creativeWorkStatus']
            ?? null;
        if (is_string($status) && $status !== '') {
            $annotation->setStatus($status);
        }

        if (isset($data['timeMode'])) {
            $mode = is_string($data['timeMode']) ? TimeMode::tryFrom($data['timeMode']) : null;
            if ($mode === null) {
                $this->fail(self::join($path, 'timeMode'), 'Unknown timeMode');
            }
            $annotation->setTimeMode($mode);
        }

        if (isset($data['created'])) {
            $annotation->setCreated($this->parseDateTime($data['created'], self::join($path, 'created')));
        }
        if (isset($data['modified'])) {
            $annotation->setModified($this->parseDateTime($data['modified'], self::join($path, 'modified')));
        }
        if (isset($data['creator'])) {
            $creator = $data['creator'];
            if (is_string($creator)) {
                $annotation->setCreator($creator);
            } elseif (is_array($creator)) {
                /** @var array<string, mixed> $creator */
                $creatorId = $this->requireString($creator, 'id', self::join($path, 'creator'));
                $creatorName = $this->optionalString($creator, 'name', self::join($path, 'creator'));
                $annotation->setCreator(CreatorAgent::person($creatorId, $creatorName));
            }
        }
        if (isset($data['generator'])) {
            $annotation->setGenerator($this->parseSoftware($data['generator'], self::join($path, 'generator')));
        }
        if (isset($data['canonical'])) {
            $annotation->setCanonical($this->requireString($data, 'canonical', $path));
        }
        if (isset($data['via'])) {
            foreach (self::asList($data['via']) as $i => $via) {
                if (!is_string($via)) {
                    $this->fail(self::join($path, "via[$i]"), 'Expected a URI string');
                }
                $annotation->addVia($via);
            }
        }
        if (array_key_exists('bodyValue', $data) && $data['bodyValue'] !== null) {
            $annotation->setBodyValue($this->requireString($data, 'bodyValue', $path));
        }
        if (isset($data['stylesheet'])) {
            $sheet = $data['stylesheet'];
            if (is_string($sheet)) {
                $annotation->setStylesheet($sheet);
            } elseif (is_array($sheet) && is_string($sheet['value'] ?? null)) {
                $annotation->setInlineStylesheet($sheet['value']);
            }
        }

        if (array_key_exists('body', $data)) {
            foreach (self::asList($data['body']) as $i => $bodyData) {
                $bodyPath = self::join($path, "body[$i]");
                $annotation->addBody($this->body($this->requireObject($bodyData, $bodyPath), $bodyPath));
            }
        }

        if (array_key_exists('target', $data)) {
            foreach (self::asList($data['target']) as $i => $targetData) {
                $targetPath = self::join($path, "target[$i]");
                $annotation->addTarget($this->target($targetData, $targetPath));
            }
        }

        $this->preserveExtra($annotation, $data, [
            ...self::COMMON_KEYS,
            'motivation', 'schema:creativeWorkStatus', 'http://schema.org/creativeWorkStatus',
            'https://schema.org/creativeWorkStatus', 'timeMode', 'created', 'modified',
            'creator', 'generator', 'canonical', 'via', 'stylesheet', 'body', 'bodyValue', 'target',
        ]);

        return $annotation;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function body(array $data, string $path): Body
    {
        $type = $data['type'] ?? null;
        if (!is_string($type)) {
            $this->fail(self::join($path, 'type'), 'Annotation body must have a string type');
        }

        return match ($type) {
            'TextualBody' => $this->textualBody($data, $path),
            'SpecificResource' => $this->specificResource($data, $path),
            'Choice' => $this->choice($data, $path),
            'Feature' => $this->feature($data, $path),
            default => $this->contentResource($data, $path),
        };
    }

    private function target(mixed $data, string $path): SpecificResource|Reference|string
    {
        if (is_string($data)) {
            return $data;
        }
        $obj = $this->requireObject($data, $path);
        if (($obj['type'] ?? null) === 'SpecificResource') {
            return $this->specificResource($obj, $path);
        }

        return $this->reference($obj, $path);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function textualBody(array $data, string $path): TextualBody
    {
        $value = $this->requireString($data, 'value', $path);
        $language = $this->optionalString($data, 'language', $path);
        $format = array_key_exists('format', $data) ? $this->optionalString($data, 'format', $path) : 'text/plain';
        try {
            $body = TextualBody::create($value, $language, $format);
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }
        if (isset($data['id'])) {
            $body->setId($this->requireString($data, 'id', $path));
        }
        if (isset($data['purpose']) && is_string($data['purpose'])) {
            $body->setPurpose(Motivation::tryFrom($data['purpose']) ?? $data['purpose']);
        }
        if (isset($data['generator'])) {
            $body->setGenerator($this->parseSoftware($data['generator'], self::join($path, 'generator')));
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function choice(array $data, string $path): Choice
    {
        $choice = Choice::create();
        foreach ($this->requireList($data['items'] ?? null, self::join($path, 'items')) as $i => $item) {
            $itemPath = self::join($path, "items[$i]");
            $obj = $this->requireObject($item, $itemPath);
            if (($obj['type'] ?? null) === 'TextualBody') {
                $choice->addItem($this->textualBody($obj, $itemPath));
            } else {
                $choice->addItem($this->contentResource($obj, $itemPath));
            }
        }

        return $choice;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function specificResource(array $data, string $path): SpecificResource
    {
        $sourcePath = self::join($path, 'source');
        $rawSource = $data['source'] ?? null;
        if (is_string($rawSource)) {
            $source = $rawSource;
        } else {
            $obj = $this->requireObject($rawSource, $sourcePath);
            $sourceType = $obj['type'] ?? null;
            if ($sourceType === 'TextualBody') {
                $source = $this->textualBody($obj, $sourcePath);
            } elseif (is_string($sourceType) && in_array($sourceType, ['Image', 'Video', 'Sound', 'Text', 'Dataset', 'Model'], true) && (isset($obj['format']) || isset($obj['width']) || isset($obj['duration']) || isset($obj['service']))) {
                $source = $this->contentResource($obj, $sourcePath);
            } else {
                $source = $this->reference($obj, $sourcePath);
            }
        }

        $resource = SpecificResource::create($source);
        if (isset($data['id'])) {
            $resource->setId($this->requireString($data, 'id', $path));
        }
        if (isset($data['purpose']) && is_string($data['purpose'])) {
            $resource->setPurpose(Motivation::tryFrom($data['purpose']) ?? $data['purpose']);
        }
        if (isset($data['styleClass'])) {
            $resource->setStyleClass($this->requireString($data, 'styleClass', $path));
        }
        if (isset($data['label'])) {
            $resource->setLabel($this->languageMap($data['label'], self::join($path, 'label')));
        }
        if (isset($data['generator'])) {
            $resource->setGenerator($this->parseSoftware($data['generator'], self::join($path, 'generator')));
        }
        if (isset($data['selector'])) {
            foreach (self::asList($data['selector']) as $i => $selectorData) {
                $selPath = self::join($path, "selector[$i]");
                $resource->addSelector($this->selector($this->requireObject($selectorData, $selPath), $selPath));
            }
        }

        return $resource;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function selector(array $data, string $path): Selector
    {
        $type = $data['type'] ?? null;
        try {
            $selector = match ($type) {
                'FragmentSelector' => FragmentSelector::fromValue(
                    $this->requireString($data, 'value', $path),
                    array_key_exists('conformsTo', $data) ? $this->optionalString($data, 'conformsTo', $path) : FragmentSelector::MEDIA_FRAGMENTS,
                ),
                'SvgSelector' => SvgSelector::create($this->requireString($data, 'value', $path)),
                'PointSelector' => PointSelector::create(
                    $this->optionalInt($data, 'x', $path),
                    $this->optionalInt($data, 'y', $path),
                    $this->optionalFloat($data, 't', $path),
                ),
                'ImageApiSelector' => ImageApiSelector::create(
                    $this->optionalString($data, 'region', $path),
                    $this->optionalString($data, 'size', $path),
                    $this->optionalString($data, 'rotation', $path),
                    $this->optionalString($data, 'quality', $path),
                    $this->optionalString($data, 'format', $path),
                ),
                'TextQuoteSelector' => TextQuoteSelector::create(
                    $this->requireString($data, 'exact', $path),
                    $this->optionalString($data, 'prefix', $path),
                    $this->optionalString($data, 'suffix', $path),
                ),
                'TextPositionSelector' => TextPositionSelector::create(
                    $this->optionalInt($data, 'start', $path) ?? $this->fail(self::join($path, 'start'), 'TextPositionSelector requires integer "start"'),
                    $this->optionalInt($data, 'end', $path) ?? $this->fail(self::join($path, 'end'), 'TextPositionSelector requires integer "end"'),
                ),
                'CssSelector' => CssSelector::create($this->requireString($data, 'value', $path)),
                'RangeSelector' => RangeSelector::create(
                    $this->selector(
                        $this->requireObject($data['startSelector'] ?? null, self::join($path, 'startSelector')),
                        self::join($path, 'startSelector'),
                    ),
                    $this->selector(
                        $this->requireObject($data['endSelector'] ?? null, self::join($path, 'endSelector')),
                        self::join($path, 'endSelector'),
                    ),
                ),
                default => $this->fail(self::join($path, 'type'), sprintf('Unsupported selector type "%s"', is_string($type) ? $type : 'untyped')),
            };
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }

        if (isset($data['refinedBy'])) {
            $refinedPath = self::join($path, 'refinedBy');
            $selector = $selector->withRefinedBy($this->selector($this->requireObject($data['refinedBy'], $refinedPath), $refinedPath));
        }

        return $selector;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function contentResource(array $data, string $path): ContentResource
    {
        $id = $this->requireString($data, 'id', $path);
        $type = $this->requireString($data, 'type', $path);
        $format = $this->optionalString($data, 'format', $path);
        $width = $this->optionalInt($data, 'width', $path);
        $height = $this->optionalInt($data, 'height', $path);
        $duration = $this->optionalFloat($data, 'duration', $path);

        try {
            $content = match ($type) {
                'Image' => $width !== null && $height !== null
                    ? Image::create($id, $format, $width, $height)
                    : UnsizedImage::create($id, $format),
                'Video' => $width !== null && $height !== null && $duration !== null
                    ? Video::create($id, $format ?? 'video/mp4', $width, $height, $duration)
                    : UnsizedVideo::create($id, $format ?? 'video/mp4', $duration ?? 1.0),
                'Sound' => Sound::create($id, $format ?? 'audio/mpeg', $duration ?? 1.0),
                'Text' => Text::create($id, $format ?? 'text/plain'),
                'Dataset' => Dataset::create($id, $format ?? 'application/octet-stream'),
                'Model' => Model3d::create($id, $format ?? 'model/gltf+json'),
                default => $this->fail(self::join($path, 'type'), sprintf('Unsupported content resource type "%s"', $type)),
            };
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }

        if (isset($data['profile'])) {
            $content->setProfile($this->requireString($data, 'profile', $path));
        }
        if (isset($data['language'])) {
            foreach (self::asList($data['language']) as $i => $lang) {
                if (!is_string($lang)) {
                    $this->fail(self::join($path, "language[$i]"), 'Language must be a string');
                }
                try {
                    $content->addLanguage($lang);
                } catch (InvalidArgumentException $e) {
                    $this->fail(self::join($path, "language[$i]"), $e->getMessage());
                }
            }
        }

        $this->applyCommon($content, $data, $path);
        $this->preserveExtra($content, $data, [
            ...self::COMMON_KEYS,
            'format', 'language', 'width', 'height', 'duration', 'profile',
        ]);

        return $content;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyCommon(Resource $resource, array $data, string $path): void
    {
        if (isset($data['label'])) {
            $resource->setLabel($this->languageMap($data['label'], self::join($path, 'label')));
        }
        if (isset($data['summary'])) {
            $resource->setSummary($this->languageMap($data['summary'], self::join($path, 'summary')));
        }
        if (isset($data['metadata'])) {
            foreach ($this->requireList($data['metadata'], self::join($path, 'metadata')) as $i => $entry) {
                $entryPath = self::join($path, "metadata[$i]");
                $obj = $this->requireObject($entry, $entryPath);
                $resource->addMetadata(MetadataEntry::create(
                    $this->languageMap($obj['label'] ?? null, self::join($entryPath, 'label')),
                    $this->languageMap($obj['value'] ?? null, self::join($entryPath, 'value')),
                ));
            }
        }
        if (isset($data['requiredStatement'])) {
            $rsPath = self::join($path, 'requiredStatement');
            $obj = $this->requireObject($data['requiredStatement'], $rsPath);
            $resource->setRequiredStatement(RequiredStatement::create(
                $this->languageMap($obj['label'] ?? null, self::join($rsPath, 'label')),
                $this->languageMap($obj['value'] ?? null, self::join($rsPath, 'value')),
            ));
        }
        if (isset($data['rights'])) {
            $rights = $this->requireString($data, 'rights', $path);
            try {
                $resource->setRights(Rights::uri($rights));
            } catch (InvalidArgumentException $e) {
                $this->fail(self::join($path, 'rights'), $e->getMessage());
            }
        }
        if (isset($data['provider'])) {
            foreach ($this->requireList($data['provider'], self::join($path, 'provider')) as $i => $provider) {
                $provPath = self::join($path, "provider[$i]");
                $resource->addProvider($this->agent($this->requireObject($provider, $provPath), $provPath));
            }
        }
        if (isset($data['thumbnail'])) {
            foreach ($this->requireList($data['thumbnail'], self::join($path, 'thumbnail')) as $i => $thumb) {
                $thumbPath = self::join($path, "thumbnail[$i]");
                $resource->addThumbnail($this->contentResource($this->requireObject($thumb, $thumbPath), $thumbPath));
            }
        }
        if (isset($data['homepage'])) {
            foreach ($this->requireList($data['homepage'], self::join($path, 'homepage')) as $i => $link) {
                $linkPath = self::join($path, "homepage[$i]");
                $obj = $this->requireObject($link, $linkPath);
                $resource->addHomepage(
                    $this->requireString($obj, 'id', $linkPath),
                    isset($obj['label']) ? $this->languageMap($obj['label'], self::join($linkPath, 'label')) : null,
                    $this->firstLanguage($obj['language'] ?? null),
                    $this->optionalString($obj, 'format', $linkPath) ?? 'text/html',
                );
            }
        }
        if (isset($data['seeAlso'])) {
            foreach ($this->requireList($data['seeAlso'], self::join($path, 'seeAlso')) as $i => $link) {
                $linkPath = self::join($path, "seeAlso[$i]");
                $obj = $this->requireObject($link, $linkPath);
                $resource->addSeeAlso(
                    $this->requireString($obj, 'id', $linkPath),
                    $this->optionalString($obj, 'format', $linkPath),
                    $this->optionalString($obj, 'profile', $linkPath),
                    isset($obj['label']) ? $this->languageMap($obj['label'], self::join($linkPath, 'label')) : null,
                    $this->optionalString($obj, 'type', $linkPath),
                    $this->firstLanguage($obj['language'] ?? null),
                );
            }
        }
        if (isset($data['rendering'])) {
            foreach ($this->requireList($data['rendering'], self::join($path, 'rendering')) as $i => $link) {
                $linkPath = self::join($path, "rendering[$i]");
                $obj = $this->requireObject($link, $linkPath);
                $url = $this->requireString($obj, 'id', $linkPath);
                $resource->addRendering(
                    $url,
                    isset($obj['label']) ? $this->languageMap($obj['label'], self::join($linkPath, 'label')) : $url,
                    $this->optionalString($obj, 'format', $linkPath) ?? 'application/octet-stream',
                    $this->optionalString($obj, 'type', $linkPath) ?? 'Text',
                    $this->firstLanguage($obj['language'] ?? null),
                    $this->optionalString($obj, 'profile', $linkPath),
                );
            }
        }
        if (isset($data['service'])) {
            foreach ($this->requireList($data['service'], self::join($path, 'service')) as $i => $service) {
                $svcPath = self::join($path, "service[$i]");
                $resource->addService($this->service($this->requireObject($service, $svcPath), $svcPath));
            }
        }
        if (isset($data['partOf'])) {
            foreach ($this->requireList($data['partOf'], self::join($path, 'partOf')) as $i => $link) {
                $linkPath = self::join($path, "partOf[$i]");
                $obj = $this->requireObject($link, $linkPath);
                if ($resource instanceof AnnotationPage && ($obj['type'] ?? null) === 'AnnotationCollection') {
                    $resource->setPartOf($this->annotationCollection($obj, $linkPath));
                } else {
                    $resource->addPartOf(
                        $this->requireString($obj, 'id', $linkPath),
                        $this->requireString($obj, 'type', $linkPath),
                        isset($obj['label']) ? $this->languageMap($obj['label'], self::join($linkPath, 'label')) : null,
                    );
                }
            }
        }
        if (isset($data['behavior'])) {
            foreach ($this->requireList($data['behavior'], self::join($path, 'behavior')) as $i => $behavior) {
                $enum = is_string($behavior) ? Behavior::tryFrom($behavior) : null;
                if ($enum === null) {
                    $this->fail(self::join($path, "behavior[$i]"), sprintf('Unknown behavior "%s"', is_string($behavior) ? $behavior : 'non-string'));
                }
                $resource->addBehavior($enum);
            }
        }
        if (isset($data['annotations'])) {
            foreach ($this->requireList($data['annotations'], self::join($path, 'annotations')) as $i => $pageData) {
                $pagePath = self::join($path, "annotations[$i]");
                $obj = $this->requireObject($pageData, $pagePath);
                $this->assertType($obj, 'AnnotationPage', $pagePath);
                $page = $this->annotationPage($obj, $pagePath);
                if (array_key_exists('items', $obj)) {
                    $page->embedded();
                } elseif ($page->getId() !== null) {
                    $page->referenced();
                }
                $resource->addAnnotationPage($page);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyNavigation(Manifest|Collection|Canvas|Range $resource, array $data, string $path): void
    {
        if (isset($data['navDate'])) {
            $resource->setNavDate($this->navDate($data['navDate'], self::join($path, 'navDate')));
        }
        if (isset($data['navPlace'])) {
            $npPath = self::join($path, 'navPlace');
            $resource->setNavPlace($this->navPlace($this->requireObject($data['navPlace'], $npPath), $npPath));
        }
        if (isset($data['placeholderCanvas'])) {
            $pcPath = self::join($path, 'placeholderCanvas');
            $obj = $this->requireObject($data['placeholderCanvas'], $pcPath);
            $this->assertType($obj, 'Canvas', $pcPath);
            $resource->setPlaceholderCanvas($this->canvas($obj, $pcPath));
        }
        if (isset($data['accompanyingCanvas'])) {
            $acPath = self::join($path, 'accompanyingCanvas');
            $obj = $this->requireObject($data['accompanyingCanvas'], $acPath);
            $this->assertType($obj, 'Canvas', $acPath);
            $resource->setAccompanyingCanvas($this->canvas($obj, $acPath));
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyViewingDirection(Manifest|Collection|Range $resource, array $data, string $path): void
    {
        if (!isset($data['viewingDirection'])) {
            return;
        }
        $direction = is_string($data['viewingDirection']) ? ViewingDirection::tryFrom($data['viewingDirection']) : null;
        if ($direction === null) {
            $this->fail(self::join($path, 'viewingDirection'), 'Unknown viewingDirection');
        }
        $resource->setViewingDirection($direction);
    }

    private function parseStart(mixed $value, string $path): SpecificResource|string
    {
        if (is_string($value)) {
            return $value;
        }
        $obj = $this->requireObject($value, $path);
        if (($obj['type'] ?? null) === 'SpecificResource') {
            return $this->specificResource($obj, $path);
        }

        return $this->requireString($obj, 'id', $path);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function agent(array $data, string $path): Agent
    {
        $agent = Agent::create(
            $this->requireString($data, 'id', $path),
            $this->languageMap($data['label'] ?? null, self::join($path, 'label')),
        );
        if (isset($data['homepage'])) {
            foreach ($this->requireList($data['homepage'], self::join($path, 'homepage')) as $i => $link) {
                $linkPath = self::join($path, "homepage[$i]");
                $obj = $this->requireObject($link, $linkPath);
                $agent->addHomepage(
                    $this->requireString($obj, 'id', $linkPath),
                    isset($obj['label']) ? $this->languageMap($obj['label'], self::join($linkPath, 'label')) : null,
                    $this->firstLanguage($obj['language'] ?? null),
                    $this->optionalString($obj, 'format', $linkPath) ?? 'text/html',
                );
            }
        }
        if (isset($data['logo'])) {
            foreach ($this->requireList($data['logo'], self::join($path, 'logo')) as $i => $logo) {
                $logoPath = self::join($path, "logo[$i]");
                $agent->addLogo($this->contentResource($this->requireObject($logo, $logoPath), $logoPath));
            }
        }
        if (isset($data['seeAlso'])) {
            foreach ($this->requireList($data['seeAlso'], self::join($path, 'seeAlso')) as $i => $link) {
                $linkPath = self::join($path, "seeAlso[$i]");
                $obj = $this->requireObject($link, $linkPath);
                $agent->addSeeAlso(
                    $this->requireString($obj, 'id', $linkPath),
                    $this->optionalString($obj, 'format', $linkPath),
                    $this->optionalString($obj, 'profile', $linkPath),
                    isset($obj['label']) ? $this->languageMap($obj['label'], self::join($linkPath, 'label')) : null,
                );
            }
        }

        return $agent;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function service(array $data, string $path): Service
    {
        $id = is_string($data['id'] ?? null) ? $data['id'] : (is_string($data['@id'] ?? null) ? $data['@id'] : null);
        $type = is_string($data['type'] ?? null) ? $data['type'] : (is_string($data['@type'] ?? null) ? $data['@type'] : null);
        if ($id === null || $id === '') {
            $this->fail(self::join($path, 'id'), 'Service must have an id or @id');
        }
        if ($type === null || $type === '') {
            $this->fail(self::join($path, 'type'), 'Service must have a type or @type');
        }
        $profile = is_string($data['profile'] ?? null) ? $data['profile'] : null;
        if ($type === 'ImageService2' && $profile !== null
            && preg_match('#^https?://iiif\.io/api/image/2/(level[012])\.json$#i', $profile, $m) === 1) {
            $profile = strtolower($m[1]);
        }

        try {
            $service = match ($type) {
                'ImageService2' => ImageService2::create($id, $profile ?? 'level0'),
                'ImageService3' => ImageService3::create($id, $profile ?? 'level0'),
                'SearchService2' => SearchService2::create($id),
                'AutoCompleteService2' => AutoCompleteService2::create($id),
                default => GenericService::create($id, $type, $profile),
            };
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }

        if ($service instanceof ImageService) {
            $w = $this->optionalInt($data, 'width', $path);
            $h = $this->optionalInt($data, 'height', $path);
            if ($w !== null && $h !== null) {
                $service->setDimensions($w, $h);
            }
            if (isset($data['protocol']) && is_string($data['protocol'])) {
                $service->setProtocol($data['protocol']);
            }
            if (isset($data['maxWidth']) && is_int($data['maxWidth'])) {
                $service->setMaxWidth($data['maxWidth']);
            }
            if (isset($data['maxHeight']) && is_int($data['maxHeight'])) {
                $service->setMaxHeight($data['maxHeight']);
            }
            if (isset($data['maxArea']) && is_int($data['maxArea'])) {
                $service->setMaxArea($data['maxArea']);
            }
            if (isset($data['sizes']) && is_array($data['sizes'])) {
                foreach ($data['sizes'] as $size) {
                    if (is_array($size) && is_int($size['width'] ?? null) && is_int($size['height'] ?? null)) {
                        $service->addSize($size['width'], $size['height']);
                    }
                }
            }
            if (isset($data['tiles']) && is_array($data['tiles'])) {
                foreach ($data['tiles'] as $tile) {
                    if (is_array($tile) && is_int($tile['width'] ?? null) && is_array($tile['scaleFactors'] ?? null)) {
                        /** @var list<int> $factors */
                        $factors = array_values(array_filter($tile['scaleFactors'], is_int(...)));
                        if ($factors !== []) {
                            $service->addTile($tile['width'], $factors, is_int($tile['height'] ?? null) ? $tile['height'] : null);
                        }
                    }
                }
            }
            foreach (['extraFormats' => 'addExtraFormat', 'extraQualities' => 'addExtraQuality', 'extraFeatures' => 'addExtraFeature'] as $prop => $method) {
                if (isset($data[$prop]) && is_array($data[$prop])) {
                    foreach ($data[$prop] as $item) {
                        if (is_string($item)) {
                            $service->{$method}($item);
                        }
                    }
                }
            }
        }

        if (isset($data['service'])) {
            foreach (self::asList($data['service']) as $i => $nested) {
                $nestedPath = self::join($path, "service[$i]");
                $service->addService($this->service($this->requireObject($nested, $nestedPath), $nestedPath));
            }
        }

        $known = [
            'id', '@id', 'type', '@type', 'profile', 'service',
            'protocol', 'width', 'height', 'sizes', 'tiles',
            'maxWidth', 'maxHeight', 'maxArea', 'extraFormats', 'extraQualities', 'extraFeatures',
        ];
        foreach ($data as $key => $value) {
            if (!in_array($key, $known, true)) {
                $service->setExtra($key, $value);
            }
        }

        return $service;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function navPlace(array $data, string $path): NavPlace
    {
        $navPlace = NavPlace::create($this->optionalString($data, 'id', $path));
        foreach ($this->requireList($data['features'] ?? [], self::join($path, 'features')) as $i => $feat) {
            $featPath = self::join($path, "features[$i]");
            $navPlace->addFeature($this->feature($this->requireObject($feat, $featPath), $featPath));
        }

        return $navPlace;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function feature(array $data, string $path): Feature
    {
        $geomPath = self::join($path, 'geometry');
        $geom = $this->requireObject($data['geometry'] ?? null, $geomPath);
        $geomType = $this->requireString($geom, 'type', $geomPath);
        $coords = $geom['coordinates'] ?? null;
        if (!is_array($coords)) {
            $this->fail(self::join($geomPath, 'coordinates'), 'GeoJSON geometry coordinates must be an array');
        }
        $props = is_array($data['properties'] ?? null) ? $data['properties'] : [];
        $label = isset($props['label']) ? $this->languageMap($props['label'], self::join($path, 'properties.label')) : null;
        $feature = Feature::geometry($geomType, $coords, $label);
        if (isset($data['id'])) {
            $feature->setId($this->requireString($data, 'id', $path));
        }

        return $feature;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function reference(array $data, string $path): Reference
    {
        $ref = Reference::create(
            $this->requireString($data, 'id', $path),
            $this->requireString($data, 'type', $path),
        );
        if (isset($data['partOf'])) {
            foreach (self::asList($data['partOf']) as $i => $part) {
                $partPath = self::join($path, "partOf[$i]");
                $obj = $this->requireObject($part, $partPath);
                $ref->addPartOf(
                    $this->requireString($obj, 'id', $partPath),
                    $this->optionalString($obj, 'type', $partPath) ?? 'Manifest',
                );
            }
        }

        return $ref;
    }

    private function canvasSegment(string $id, string $path): CanvasSegment
    {
        if (!str_contains($id, '#')) {
            return CanvasSegment::create($id);
        }
        [$canvasId, $fragment] = explode('#', $id, 2);
        $time = FragmentSelector::parseTime($fragment);
        if ($time === null) {
            return CanvasSegment::create($id);
        }
        try {
            return CanvasSegment::create($canvasId, $time['start'], $time['end']);
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }
    }

    private function parseSoftware(mixed $value, string $path): Software
    {
        if (is_string($value)) {
            return Software::create($value);
        }
        $obj = $this->requireObject($value, $path);
        $id = $this->optionalString($obj, 'id', $path);
        $name = $this->optionalString($obj, 'name', $path) ?? $id;
        if ($name === null || $name === '') {
            $this->fail($path, 'Software must have a name or id');
        }

        return Software::create($name, $id);
    }

    private function navDate(mixed $value, string $path): NavDate
    {
        if (!is_string($value)) {
            $this->fail($path, 'navDate must be an ISO-8601 date string');
        }
        try {
            return NavDate::fromString($value);
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }
    }

    private function parseDateTime(mixed $value, string $path): \DateTimeImmutable
    {
        if (!is_string($value)) {
            $this->fail($path, 'Expected an ISO-8601 timestamp string');
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $e) {
            $this->fail($path, 'Invalid timestamp: ' . $e->getMessage());
        }
    }

    private function pageLinkId(mixed $value, string $path): string
    {
        if (is_string($value)) {
            return $value;
        }
        $obj = $this->requireObject($value, $path);

        return $this->requireString($obj, 'id', $path);
    }

    private function languageMap(mixed $value, string $path): LanguageMap
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->fail($path, 'Expected a IIIF language map object');
        }
        /** @var array<string, list<string|null>> $normalized */
        $normalized = [];
        foreach ($value as $lang => $entries) {
            if (!is_string($lang)) {
                $this->fail($path, 'Language map keys must be BCP 47 language strings');
            }
            $list = $this->requireList($entries, self::join($path, $lang));
            $strings = [];
            foreach ($list as $i => $entry) {
                if (!is_string($entry)) {
                    $this->fail(self::join($path, "{$lang}[$i]"), 'Language map values must be strings');
                }
                $strings[] = $entry;
            }
            $normalized[$lang] = $strings;
        }
        try {
            return LanguageMap::from($normalized);
        } catch (InvalidArgumentException $e) {
            $this->fail($path, $e->getMessage());
        }
    }

    private function firstLanguage(mixed $value): ?string
    {
        $list = self::asList($value);

        return is_string($list[0] ?? null) ? $list[0] : null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $known
     */
    private function preserveExtra(Resource $resource, array $data, array $known): void
    {
        foreach ($data as $key => $value) {
            if (!in_array($key, $known, true)) {
                $resource->setExtra($key, $value);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertType(array $data, string $expected, string $path): void
    {
        if (($data['type'] ?? null) !== $expected) {
            $this->fail(self::join($path, 'type'), sprintf('Expected type "%s"', $expected));
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireString(array $data, string $key, string $path): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            $this->fail(self::join($path, $key), sprintf('Expected a non-empty string for "%s"', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalString(array $data, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_string($data[$key])) {
            $this->fail(self::join($path, $key), sprintf('Expected a string for "%s"', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalInt(array $data, string $key, string $path): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_int($data[$key])) {
            $this->fail(self::join($path, $key), sprintf('Expected an integer for "%s"', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalFloat(array $data, string $key, string $path): ?float
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_int($data[$key]) && !is_float($data[$key])) {
            $this->fail(self::join($path, $key), sprintf('Expected a number for "%s"', $key));
        }

        return (float) $data[$key];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireObject(mixed $value, string $path): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->fail($path, 'Expected a JSON object');
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function requireList(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->fail($path, 'Expected a JSON array');
        }

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function asList(mixed $value): array
    {
        return match (true) {
            $value === null => [],
            is_array($value) && array_is_list($value) => $value,
            default => [$value],
        };
    }

    private static function join(string $path, string $segment): string
    {
        return $path === '' ? $segment : $path . '.' . $segment;
    }

    private function fail(string $path, string $message): never
    {
        throw new InvalidResourceException([Violation::error($path, $message, 'parse-error')]);
    }
}
