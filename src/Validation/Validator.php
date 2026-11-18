<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Validation;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\CanvasSegment;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Content\Spatial;
use Pcw\Iiif\Presentation\Model\Content\Temporal;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Content\UnsizedImage;
use Pcw\Iiif\Presentation\Model\LinkedResource;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Model\Reference;
use Pcw\Iiif\Presentation\Model\Resource;
use Pcw\Iiif\Presentation\Search\SearchResponse;

/**
 * Walks a resource tree and reports what would make it invalid IIIF (errors)
 * or is probably a mistake (warnings).
 */
final class Validator
{
    /**
     * Motivations that mean nothing without a body. Highlighting, bookmarking and the other W3C
     * motivations may have none.
     */
    private const BODY_REQUIRED = [
        Motivation::Painting,
        Motivation::Supplementing,
        Motivation::Commenting,
        Motivation::Describing,
        Motivation::Identifying,
        Motivation::Linking,
        Motivation::Tagging,
        Motivation::Classifying,
        Motivation::Replying,
    ];

    /** @var list<Rule> */
    private array $rules = [];
    /** @var list<Violation> */
    private array $violations = [];
    /** The Manifest whose structures are being checked. */
    private ?Manifest $manifest = null;

    public function addRule(Rule $rule): self
    {
        $this->rules[] = $rule;

        return $this;
    }

    /**
     * @param Manifest|null $manifest optional context for checking standalone Range canvas references and times
     *
     * @return list<Violation>
     */
    public function validate(Resource|SearchResponse $resource, ?Manifest $manifest = null): array
    {
        $this->violations = [];
        $this->manifest = $manifest;
        try {
            if ($resource instanceof SearchResponse) {
                // A search response is valid when each annotation it returns is.
                foreach ($resource->getResults() as $i => $annotation) {
                    $this->visit($annotation, "items[$i]");
                }
            } else {
                $this->visit($resource, '');
            }
        } finally {
            $this->manifest = null;
        }
        $violations = $this->violations;
        $this->violations = [];

        return $violations;
    }

    /**
     * True if there are no errors (warnings are allowed).
     */
    public function isValid(Resource $resource): bool
    {
        foreach ($this->validate($resource) as $violation) {
            if ($violation->isError()) {
                return false;
            }
        }

        return true;
    }

    private function visit(Resource $resource, string $path): void
    {
        $this->checkCommon($resource, $path);

        if ($resource instanceof Collection) {
            $this->checkCollection($resource, $path);
        } elseif ($resource instanceof Manifest) {
            $this->checkManifest($resource, $path);
        } elseif ($resource instanceof Canvas) {
            $this->checkCanvas($resource, $path);
        } elseif ($resource instanceof AnnotationPage) {
            $this->checkAnnotationPage($resource, $path);
        } elseif ($resource instanceof Range) {
            $this->checkRange($resource, $path);
        } elseif ($resource instanceof Annotation) {
            $this->checkAnnotation($resource, $path);
        }

        foreach ($this->rules as $rule) {
            foreach ($rule->check($resource, $path) as $violation) {
                $this->violations[] = $violation;
            }
        }
    }

    private function checkCommon(Resource $resource, string $path): void
    {
        $id = $resource->getId();
        if ($id === null) {
            if (!$resource instanceof AnnotationPage) {
                $this->error($path, sprintf('%s must have an id', $resource->getType()), 'id-required');
            }
        } elseif (!self::isHttpUri($id)) {
            $this->error(self::join($path, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $id), 'id-uri');
        }

        foreach ([
            'homepage' => $resource->getHomepages(),
            'seeAlso' => $resource->getSeeAlso(),
            'rendering' => $resource->getRenderings(),
            'partOf' => $resource->getPartOf(),
        ] as $property => $links) {
            foreach ($links as $i => $link) {
                $this->checkLink($link, self::join($path, sprintf('%s[%d]', $property, $i)));
            }
        }

        foreach ($resource->getThumbnails() as $i => $thumbnail) {
            $this->visit($thumbnail, self::join($path, sprintf('thumbnail[%d]', $i)));
        }

        foreach ($resource->getAnnotationPages() as $i => $page) {
            $pagePath = self::join($path, sprintf('annotations[%d]', $i));
            if ($page->getId() === null) {
                $this->warning($pagePath, 'AnnotationPage has no id, so it can only be embedded, not referenced', 'page-id');
            }
            $this->visit($page, $pagePath);
        }
    }

    private function checkCollection(Collection $collection, string $path): void
    {
        if ($collection->getLabel() === null || $collection->getLabel()->isEmpty()) {
            $this->error(self::join($path, 'label'), 'Collection must have a label', 'collection-label');
        }
        foreach ($collection->getItems() as $i => $member) {
            $memberPath = self::join($path, sprintf('items[%d]', $i));
            if (!self::isHttpUri($member->getId())) {
                $this->error(self::join($memberPath, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $member->getId()), 'id-uri');
            }
            if ($member->getLabel() === null || $member->getLabel()->isEmpty()) {
                $this->warning(self::join($memberPath, 'label'), sprintf('%s has no label, so it is listed untitled', $member->getType()), 'collection-member-label');
            }
        }
        $this->checkCoverCanvas($collection->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'));
        $this->checkCoverCanvas($collection->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'));
    }

    private function checkManifest(Manifest $manifest, string $path): void
    {
        if ($manifest->getLabel() === null || $manifest->getLabel()->isEmpty()) {
            $this->error(self::join($path, 'label'), 'Manifest must have a label', 'manifest-label');
        }
        if ($manifest->getItems() === []) {
            $this->error(self::join($path, 'items'), 'Manifest must have at least one Canvas', 'manifest-items');
        }
        foreach ($manifest->getItems() as $i => $canvas) {
            $this->visit($canvas, self::join($path, sprintf('items[%d]', $i)));
        }

        $start = $manifest->getStart();
        $startId = $start instanceof SpecificResource ? $start->getSourceId() : $start;
        if ($startId !== null && $manifest->canvas($startId) === null) {
            $this->warning(self::join($path, 'start'), sprintf('start "%s" is not a Canvas in this Manifest', $startId), 'manifest-start');
        }

        $this->checkCoverCanvas($manifest->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'));
        $this->checkCoverCanvas($manifest->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'));

        $this->manifest = $manifest;
        foreach ($manifest->getStructures() as $i => $range) {
            $this->visit($range, self::join($path, sprintf('structures[%d]', $i)));
        }
        $this->manifest = null;
    }

    /**
     * Canvas references are checked against the Manifest when the Range is validated as part of one.
     */
    private function checkRange(Range $range, string $path): void
    {
        if ($range->getLabel() === null || $range->getLabel()->isEmpty()) {
            $this->warning(self::join($path, 'label'), 'Range has no label, so it shows up untitled in a table of contents', 'range-label');
        }
        if ($range->getItems() === []) {
            $this->error(self::join($path, 'items'), 'Range must have at least one item', 'range-items');
        }

        foreach ($range->getItems() as $i => $item) {
            $itemPath = self::join($path, sprintf('items[%d]', $i));
            if ($item instanceof Range) {
                $this->visit($item, $itemPath);
            } elseif ($item instanceof SpecificResource) {
                $this->checkRangeCanvas($item->getSourceId() ?? '', self::join($itemPath, 'source'));
            } else {
                $this->checkSegment($item, $itemPath);
            }
        }
    }

    /**
     * @return Canvas|null the Canvas, if the Range is being checked as part of a Manifest that has it
     */
    private function checkRangeCanvas(string $canvasId, string $path): ?Canvas
    {
        if (!self::isHttpUri($canvasId)) {
            $this->error($path, sprintf('id "%s" must be an absolute http(s) URI', $canvasId), 'range-canvas-uri');
        }
        if ($this->manifest === null) {
            return null;
        }
        $canvas = $this->manifest->canvas($canvasId);
        if ($canvas === null) {
            $this->warning($path, sprintf('"%s" is not a Canvas in this Manifest', $canvasId), 'range-canvas');
        }

        return $canvas;
    }

    private function checkSegment(CanvasSegment $segment, string $path): void
    {
        $canvas = $this->checkRangeCanvas($segment->canvasId, self::join($path, 'id'));
        if ($canvas === null) {
            return;
        }
        if ($segment->start === null && $segment->end === null) {
            return;
        }
        $duration = $canvas->getDuration();
        if ($duration === null) {
            $this->error(self::join($path, 'id'), sprintf('Canvas "%s" has no duration, so a time segment of it is meaningless', $segment->canvasId), 'range-time');
        } elseif (max($segment->start ?? 0.0, $segment->end ?? 0.0) > $duration) {
            $this->warning(self::join($path, 'id'), sprintf('Segment "%s" runs past the Canvas duration (%s)', $segment->getId(), (string) $duration), 'range-time');
        }
    }

    private function checkCanvas(Canvas $canvas, string $path): void
    {
        $hasDimensions = $canvas->getWidth() !== null && $canvas->getHeight() !== null;
        $hasDuration = $canvas->getDuration() !== null;

        if (!$hasDimensions && !$hasDuration) {
            $this->error($path, 'Canvas must have width and height, or a duration (or both)', 'canvas-extent');
        }

        foreach ($canvas->getItems() as $p => $page) {
            $pagePath = self::join($path, sprintf('items[%d]', $p));
            $this->visit($page, $pagePath);

            foreach ($page->getItems() as $a => $annotation) {
                foreach ($annotation->getBodies() as $b => $body) {
                    $bodyPath = self::join($pagePath, sprintf('items[%d].body', $a) . (count($annotation->getBodies()) > 1 ? sprintf('[%d]', $b) : ''));
                    foreach ($body instanceof Choice ? $body->getItems() : [$body] as $content) {
                        if ($content instanceof ContentResource) {
                            $this->checkPaintedContent($content, $bodyPath, $hasDimensions, $hasDuration);
                        }
                    }
                }
            }
        }

        $this->checkCoverCanvas($canvas->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'));
        $this->checkCoverCanvas($canvas->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'));
    }

    private function checkPaintedContent(ContentResource $content, string $path, bool $canvasHasDimensions, bool $canvasHasDuration): void
    {
        if ($content instanceof UnsizedImage) {
            $this->error($path, 'An Image painted on a Canvas must have width and height; use Image::create()', 'painted-image-size');
        }
        if ($content instanceof Spatial && !$canvasHasDimensions) {
            $this->error($path, sprintf('A Canvas painted with %s must have width and height', $content->getType()), 'canvas-dimensions');
        }
        if ($content instanceof Temporal && !$canvasHasDuration) {
            $this->error($path, sprintf('A Canvas painted with %s must have a duration', $content->getType()), 'canvas-duration');
        }
    }

    private function checkCoverCanvas(?Canvas $cover, string $path): void
    {
        if ($cover === null) {
            return;
        }
        if ($cover->getPlaceholderCanvas() !== null || $cover->getAccompanyingCanvas() !== null) {
            $this->error($path, 'A placeholderCanvas or accompanyingCanvas must not have its own placeholderCanvas or accompanyingCanvas', 'cover-nesting');
        }
        $this->visit($cover, $path);
    }

    private function checkAnnotationPage(AnnotationPage $page, string $path): void
    {
        foreach ($page->getItems() as $i => $annotation) {
            $this->visit($annotation, self::join($path, sprintf('items[%d]', $i)));
        }
    }

    private function checkAnnotation(Annotation $annotation, string $path): void
    {
        if ($annotation->getMotivations() === []) {
            $this->error(self::join($path, 'motivation'), 'Annotation must have a motivation', 'annotation-motivation');
        }
        if ($annotation->getTargets() === []) {
            $this->error(self::join($path, 'target'), 'Annotation must have a target', 'annotation-target');
        }
        foreach ($annotation->getTargets() as $i => $target) {
            $targetId = match (true) {
                is_string($target) => $target,
                $target instanceof SpecificResource => $target->getSourceId(),
                $target instanceof Reference => $target->id,
                default => null,
            };
            if ($targetId !== null && !self::isHttpUri($targetId)) {
                $this->error(self::join($path, sprintf('target[%d]', $i)), sprintf('target "%s" must be an absolute http(s) URI', $targetId), 'annotation-target-uri');
            }
        }

        $bodies = $annotation->getBodies();
        if ($bodies === []) {
            foreach ($annotation->getMotivations() as $motivation) {
                if (in_array($motivation, self::BODY_REQUIRED, true)) {
                    $this->error(self::join($path, 'body'), sprintf('A %s annotation must have a body', $motivation->value), 'annotation-body');
                    break;
                }
            }
        }
        // A link may also say what it is in text (IIIF Cookbook recipe 0022), but it goes to one place.
        $linked = array_filter($bodies, static fn (Body $b): bool => !$b instanceof TextualBody && !$b instanceof Choice);
        if (count($linked) > 1 && $annotation->getMotivations() === [Motivation::Linking]) {
            $this->error(self::join($path, 'body'), sprintf('A linking annotation must link to one resource, %d given; use one annotation per link', count($linked)), 'annotation-linking-body');
        }

        $supplementing = $annotation->hasMotivation(Motivation::Supplementing);
        foreach ($bodies as $i => $body) {
            $bodyPath = self::join($path, 'body' . (count($bodies) > 1 ? sprintf('[%d]', $i) : ''));
            if ($body instanceof Choice) {
                $this->checkChoice($body, $bodyPath);
            } elseif ($body instanceof ContentResource) {
                $this->visit($body, $bodyPath);
            }
            if ($supplementing && ($body instanceof Choice || $body instanceof ContentResource)) {
                $this->checkSupplementLanguages($body, $bodyPath);
            }
        }
    }

    /**
     * Captions and transcripts need a language so viewers can label them and pick one.
     */
    private function checkSupplementLanguages(ContentResource|Choice $body, string $path): void
    {
        $isChoice = $body instanceof Choice;
        foreach ($isChoice ? $body->getItems() : [$body] as $i => $content) {
            if ($content instanceof Text && $content->getLanguages() === []) {
                $this->warning(
                    $isChoice ? self::join($path, sprintf('items[%d]', $i)) : $path,
                    'Captions or transcript file has no language; viewers can\'t label it or offer a choice',
                    'supplement-language',
                );
            }
        }
    }

    private function checkChoice(Choice $choice, string $path): void
    {
        $items = $choice->getItems();
        if ($items === []) {
            $this->error($path, 'Choice must have at least one item', 'choice-items');

            return;
        }
        $types = array_unique(array_map(static fn (ContentResource|TextualBody $c): string => $c->getType(), $items));
        if (count($types) > 1) {
            $this->warning($path, sprintf('Choice mixes content types (%s); clients may only offer one kind', implode(', ', $types)), 'choice-kinds');
        }
        foreach ($items as $i => $item) {
            if ($item instanceof ContentResource) {
                $this->visit($item, self::join($path, sprintf('items[%d]', $i)));
            }
        }
    }

    private function checkLink(LinkedResource $link, string $path): void
    {
        if (!self::isHttpUri($link->id)) {
            $this->error(self::join($path, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $link->id), 'link-uri');
        }
    }

    private function error(string $path, string $message, string $rule): void
    {
        $this->violations[] = Violation::error($path, $message, $rule);
    }

    private function warning(string $path, string $message, string $rule): void
    {
        $this->violations[] = Violation::warning($path, $message, $rule);
    }

    private static function isHttpUri(string $value): bool
    {
        return preg_match('#^https?://[^\s/?\#]+[^\s]*$#i', $value) === 1;
    }

    private static function join(string $path, string $segment): string
    {
        return $path === '' ? $segment : $path . '.' . $segment;
    }
}
