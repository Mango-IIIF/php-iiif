<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Input;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\CanvasSegment;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\Behavior;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\RequiredStatement;
use Pcw\Iiif\Presentation\Value\Rights;

/**
 * Strict, bounded ingestion of Collection listings, Ranges and structures arrays.
 * Unsupported properties are errors, never silently discarded. Text becomes plain text.
 * No remote contexts or resources are fetched.
 */
final readonly class PresentationInput
{
    private const CONTEXT = 'http://iiif.io/api/presentation/3/context.json';

    /**
     * @param positive-int $maxDepth JSON nesting limit, a safeguard for any input
     * @param int|null $maxRangeLevels how deeply Ranges may nest, at least 1, counting a top-level
     *        Range as level 1: e.g. 2 for chapters with sections and nothing below. Null for no limit.
     */
    public function __construct(
        private int $maxBytes = 1048576,
        private int $maxDepth = 64,
        private ?int $maxRangeLevels = null,
    ) {
        if ($maxBytes < 1 || $maxDepth < 4 || $maxDepth > 512) {
            throw new \InvalidArgumentException('maxBytes must be positive and maxDepth must be between 4 and 512');
        }
        if ($maxRangeLevels !== null && $maxRangeLevels < 1) {
            throw new \InvalidArgumentException('maxRangeLevels must be at least 1');
        }
    }

    /** @param string|array<array-key, mixed>|\stdClass $input */
    public function collection(string|array|\stdClass $input): InputResult
    {
        return $this->process($input, 'Collection');
    }

    /** @param string|array<array-key, mixed>|\stdClass $input */
    public function range(string|array|\stdClass $input, ?Manifest $manifest = null): InputResult
    {
        return $this->process($input, 'Range', $manifest);
    }

    /** Accepts the value of a Manifest's structures property.
     * @param string|array<array-key, mixed>|\stdClass $input
     */
    public function structures(string|array|\stdClass $input, ?Manifest $manifest = null): InputResult
    {
        return $this->process($input, 'structures', $manifest);
    }

    /** @param string|array<array-key, mixed>|\stdClass $input */
    private function process(string|array|\stdClass $input, string $kind, ?Manifest $manifest = null): InputResult
    {
        /** @var list<Violation> $violations */
        $violations = [];
        try {
            $json = is_string($input) ? $input : json_encode($input, JSON_THROW_ON_ERROR, $this->maxDepth);
            if (strlen($json) > $this->maxBytes) {
                $this->fail($violations, '', 'Input exceeds the byte limit', 'input-size');
            }
            $decoded = json_decode($json, false, $this->maxDepth, JSON_THROW_ON_ERROR);
            $serializer = new Serializer();
            if ($kind === 'structures') {
                $resources = [];
                $data = [];
                foreach ($this->list($violations, $decoded, 'structures') as $i => $value) {
                    $range = $this->node($violations, $value, 'Range', "structures[$i]", $manifest);
                    if (!$range instanceof Range) {
                        throw new \LogicException('Expected Range');
                    }
                    $resources[] = $range;
                    $data[] = $serializer->normalize($range, new SerializationOptions(includeContext: false));
                }

                return $this->result($resources, $data, $violations);
            }
            $resource = $this->node($violations, $decoded, $kind, '', $manifest);

            return $this->result($resource, $serializer->normalize($resource), $violations);
        } catch (\JsonException $e) {
            $violations[] = Violation::error('', 'Invalid JSON or nesting limit exceeded: ' . $e->getMessage(), 'input-json');
        } catch (InputFailure) {
            // The located error was recorded by fail().
        }

        return new InputResult(null, null, $violations);
    }

    /**
     * @param Collection|Range|list<Range> $resource
     * @param array<string, mixed>|list<array<string, mixed>> $data
     * @param list<Violation> $violations
     */
    private function result(Collection|Range|array $resource, array $data, array $violations): InputResult
    {
        foreach ($violations as $violation) {
            if ($violation->isError()) {
                return new InputResult(null, null, $violations);
            }
        }

        return new InputResult($resource, $data, $violations);
    }

    /**
     * @param list<Violation> $violations
     */
    private function node(array &$violations, mixed $value, string $type, string $path, ?Manifest $manifest = null, int $level = 1): Collection|Range
    {
        if ($type === 'Range' && $this->maxRangeLevels !== null && $level > $this->maxRangeLevels) {
            $this->fail($violations, $path, sprintf('Ranges can be nested at most %d level%s deep', $this->maxRangeLevels, $this->maxRangeLevels === 1 ? '' : 's'), 'input-range-levels');
        }
        $object = $this->object($violations, $value, $path);
        $keys = ['@context', 'id', 'type', 'label', 'summary', 'metadata', 'requiredStatement', 'rights', 'behavior', 'items'];
        if ($type === 'Range') {
            $keys[] = 'thumbnail';
        }
        $this->keys($violations, $object, $keys, $path);
        if (property_exists($object, '@context') && $object->{'@context'} !== self::CONTEXT) {
            $this->fail($violations, $this->at($path, '@context'), 'Only the IIIF Presentation 3 context is supported');
        }
        if (($object->type ?? null) !== $type) {
            $this->fail($violations, $this->at($path, 'type'), "Expected $type");
        }
        $id = $this->uri($violations, $object->id ?? null, $this->at($path, 'id'));
        $label = property_exists($object, 'label') ? $this->language($violations, $object->label, $this->at($path, 'label')) : null;
        $resource = $type === 'Collection' ? Collection::create($id, $label) : Range::create($id, $label);
        if ($resource instanceof Range && property_exists($object, 'thumbnail')) {
            foreach ($this->list($violations, $object->thumbnail, $this->at($path, 'thumbnail')) as $i => $thumbnail) {
                $this->addThumbnail($violations, $resource, $thumbnail, $this->at($path, "thumbnail[$i]"));
            }
        }
        if (property_exists($object, 'summary')) {
            $resource->setSummary($this->language($violations, $object->summary, $this->at($path, 'summary')));
        }
        if (property_exists($object, 'rights')) {
            $rights = $this->uri($violations, $object->rights, $this->at($path, 'rights'));
            if (!Rights::isAllowed($rights)) {
                $this->fail($violations, $this->at($path, 'rights'), 'Unsupported rights namespace');
            }
            $resource->setRights($rights);
        }
        if (property_exists($object, 'metadata')) {
            foreach ($this->list($violations, $object->metadata, $this->at($path, 'metadata')) as $i => $entry) {
                [$key, $text] = $this->pair($violations, $entry, $this->at($path, "metadata[$i]"));
                $resource->addMetadata(MetadataEntry::create($key, $text));
            }
        }
        if (property_exists($object, 'requiredStatement')) {
            [$key, $text] = $this->pair($violations, $object->requiredStatement, $this->at($path, 'requiredStatement'));
            $resource->setRequiredStatement(RequiredStatement::create($key, $text));
        }
        if (property_exists($object, 'behavior')) {
            foreach ($this->list($violations, $object->behavior, $this->at($path, 'behavior')) as $i => $behavior) {
                $enum = is_string($behavior) ? Behavior::tryFrom($behavior) : null;
                if ($enum === null) {
                    $this->fail($violations, $this->at($path, "behavior[$i]"), 'Unknown behavior');
                }
                $resource->addBehavior($enum);
            }
        }
        $items = property_exists($object, 'items') ? $this->list($violations, $object->items, $this->at($path, 'items')) : [];
        foreach ($items as $i => $item) {
            $itemPath = $this->at($path, "items[$i]");
            if ($resource instanceof Collection) {
                $member = $this->object($violations, $item, $itemPath);
                $this->keys($violations, $member, ['id', 'type', 'label'], $itemPath);
                if (!in_array($member->type ?? null, ['Manifest', 'Collection'], true)) {
                    $this->fail($violations, $this->at($itemPath, 'type'), 'Expected Manifest or Collection reference');
                }
                $resource->addItem(ManifestReference::create(
                    $this->uri($violations, $member->id ?? null, $this->at($itemPath, 'id')),
                    property_exists($member, 'label') ? $this->language($violations, $member->label, $this->at($itemPath, 'label')) : null,
                    $member->type,
                ));
            } else {
                $member = $this->object($violations, $item, $itemPath);
                if (($member->type ?? null) === 'Range') {
                    $child = $this->node($violations, $member, 'Range', $itemPath, null, $level + 1);
                    if ($child instanceof Range) {
                        $resource->addItem($child);
                    }
                } elseif (($member->type ?? null) === 'Canvas') {
                    $this->keys($violations, $member, ['id', 'type'], $itemPath);
                    $resource->addItem($this->segment($violations, $this->uri($violations, $member->id ?? null, $this->at($itemPath, 'id')), $itemPath));
                } else {
                    $this->fail($violations, $this->at($itemPath, 'type'), 'Expected Range or Canvas reference');
                }
            }
        }
        // Ranges are validated recursively by the outermost validator call.
        if ($path === '' || str_starts_with($path, 'structures[') && !str_contains($path, '.')) {
            foreach ((new Validator())->validate($resource, $manifest) as $violation) {
                $violations[] = new Violation($violation->severity, $this->at($path, $violation->path), $violation->message, $violation->rule);
            }
        }

        return $resource;
    }

    /**
     * @param list<Violation> $violations
     */
    private function addThumbnail(array &$violations, Range $resource, mixed $value, string $path): void
    {
        $image = $this->object($violations, $value, $path);
        $this->keys($violations, $image, ['id', 'type', 'format', 'width', 'height', 'label'], $path);
        if (($image->type ?? null) !== 'Image') {
            $this->fail($violations, $this->at($path, 'type'), 'Expected an Image thumbnail');
        }
        $id = $this->uri($violations, $image->id ?? null, $this->at($path, 'id'));
        $rawFormat = $image->format ?? null;
        if (property_exists($image, 'format') && !is_string($rawFormat)) {
            $this->fail($violations, $this->at($path, 'format'), 'Expected a media type string');
        }
        $format = is_string($rawFormat) ? $rawFormat : null;
        $size = [];
        if (property_exists($image, 'width') || property_exists($image, 'height')) {
            foreach (['width', 'height'] as $dimension) {
                $pixels = $image->{$dimension} ?? null;
                if (!is_int($pixels) || $pixels < 1) {
                    $this->fail($violations, $this->at($path, $dimension), 'Expected a positive integer');
                }
                $size[$dimension] = $pixels;
            }
        }
        try {
            $thumbnail = $size === []
                ? Image::withoutDimensions($id, $format)
                : Image::create($id, $format, $size['width'], $size['height']);
        } catch (InvalidArgumentException $e) {
            $this->fail($violations, $this->at($path, 'format'), $e->getMessage());
        }
        if (property_exists($image, 'label')) {
            $thumbnail->setLabel($this->language($violations, $image->label, $this->at($path, 'label')));
        }
        $resource->addThumbnail($thumbnail);
    }

    /**
     * @param list<Violation> $violations
     */
    private function segment(array &$violations, string $id, string $path): CanvasSegment
    {
        if (!str_contains($id, '#')) {
            return CanvasSegment::create($id);
        }
        [$canvas, $fragment] = explode('#', $id, 2);
        if (preg_match('/^t=([0-9]+(?:\.[0-9]+)?)(?:,([0-9]+(?:\.[0-9]+)?))?$/D', $fragment, $matches) !== 1) {
            $this->fail($violations, $this->at($path, 'id'), 'Only numeric time fragments are supported');
        }
        try {
            return CanvasSegment::create($canvas, (float) $matches[1], isset($matches[2]) ? (float) $matches[2] : null);
        } catch (InvalidArgumentException $e) {
            $this->fail($violations, $this->at($path, 'id'), $e->getMessage());
        }
    }

    /**
     * @param list<Violation> $violations
     *
     * @return array{LanguageMap, LanguageMap}
     */
    private function pair(array &$violations, mixed $value, string $path): array
    {
        $object = $this->object($violations, $value, $path);
        $this->keys($violations, $object, ['label', 'value'], $path);

        return [
            $this->language($violations, $object->label ?? null, $this->at($path, 'label')),
            $this->language($violations, $object->value ?? null, $this->at($path, 'value')),
        ];
    }

    /**
     * @param list<Violation> $violations
     */
    private function language(array &$violations, mixed $value, string $path): LanguageMap
    {
        $object = $this->object($violations, $value, $path);
        $clean = [];
        foreach (get_object_vars($object) as $language => $values) {
            $language = (string) $language;
            $entryPath = $this->at($path, $language);
            if (!LanguageMap::isValidLanguage($language)) {
                $this->fail($violations, $entryPath, 'Invalid language code');
            }
            $clean[$language] = [];
            foreach ($this->list($violations, $values, $entryPath) as $i => $text) {
                if (!is_string($text)) {
                    $this->fail($violations, $entryPath . "[$i]", 'Expected a string');
                }
                $plain = $this->plainText($violations, $text, $entryPath . "[$i]");
                if ($plain !== $text) {
                    $violations[] = Violation::warning($entryPath . "[$i]", 'Markup or control characters removed; output is plain text', 'input-sanitized');
                }
                $clean[$language][] = $plain;
            }
        }
        $map = LanguageMap::from($clean);
        if ($map->isEmpty()) {
            $this->fail($violations, $path, 'Expected a non-empty language map after cleaning');
        }

        return $map;
    }

    /**
     * Deliberately removes all markup, including encoded markup, rather than preserving HTML.
     *
     * @param list<Violation> $violations
     */
    private function plainText(array &$violations, string $text, string $path): string
    {
        // Decode to a fixed point so encoded tags cannot reappear on a later decode.
        for ($i = 0; $i < 16; ++$i) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }
        if (html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $text) {
            $this->fail($violations, $path, 'Excessive entity encoding', 'input-text');
        }
        $text = strip_tags($text);

        // No markup delimiters survive, including malformed tags and decoded entities.
        return str_replace(['<', '>'], '', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '');
    }

    /**
     * @param list<Violation> $violations
     */
    private function uri(array &$violations, mixed $value, string $path): string
    {
        if (!is_string($value) || preg_match('~^https?://~i', $value) !== 1
            || filter_var($value, FILTER_VALIDATE_URL) === false
            || preg_match('/[\x00-\x20\x7F<>"\x27\\\\]/', $value) === 1) {
            $this->fail($violations, $path, 'Expected an absolute HTTP(S) URL without unsafe characters');
        }

        return $value;
    }

    /**
     * @param list<Violation> $violations
     */
    private function object(array &$violations, mixed $value, string $path): \stdClass
    {
        if (!$value instanceof \stdClass) {
            $this->fail($violations, $path, 'Expected a JSON object');
        }

        return $value;
    }

    /**
     * @param list<Violation> $violations
     *
     * @return list<mixed>
     */
    private function list(array &$violations, mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->fail($violations, $path, 'Expected a JSON array');
        }

        return $value;
    }

    /**
     * @param list<Violation> $violations
     * @param list<string> $allowed
     */
    private function keys(array &$violations, \stdClass $object, array $allowed, string $path): void
    {
        foreach (array_keys(get_object_vars($object)) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->fail($violations, $this->at($path, (string) $key), 'Unsupported property', 'input-property');
            }
        }
    }

    private function at(string $path, string $property): string
    {
        return $path === '' ? $property : ($property === '' ? $path : $path . '.' . $property);
    }

    /**
     * @param list<Violation> $violations
     */
    private function fail(array &$violations, string $path, string $message, string $rule = 'input-shape'): never
    {
        $violations[] = Violation::error($path, $message, $rule);
        throw new InputFailure();
    }
}
