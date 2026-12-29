<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Validation;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Model\Agent;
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
use Pcw\Iiif\Presentation\Model\Service\Service;
use Pcw\Iiif\Presentation\Search\SearchResponse;
use Pcw\Iiif\Presentation\Value\Behavior;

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

    /**
     * IIIF Presentation 3.0 behavior applicability by resource type.
     *
     * @var array<string, list<string>>
     */
    private const BEHAVIOR_TARGETS = [
        'auto-advance' => ['Collection', 'Manifest', 'Canvas', 'Range'],
        'no-auto-advance' => ['Collection', 'Manifest', 'Canvas', 'Range'],
        'repeat' => ['Collection', 'Manifest', 'Range'],
        'no-repeat' => ['Collection', 'Manifest', 'Range'],
        'unordered' => ['Collection', 'Manifest', 'Range'],
        'individuals' => ['Collection', 'Manifest', 'Range'],
        'continuous' => ['Collection', 'Manifest', 'Range'],
        'paged' => ['Collection', 'Manifest', 'Range'],
        'facing-pages' => ['Canvas'],
        'non-paged' => ['Canvas'],
        'multi-part' => ['Collection'],
        'together' => ['Collection'],
        'sequence' => ['Range'],
        'thumbnail-nav' => ['Range'],
        'no-nav' => ['Range'],
        'hidden' => ['AnnotationCollection', 'AnnotationPage', 'Annotation', 'Image', 'Video', 'Sound', 'Text', 'Dataset', 'Model'],
    ];

    /**
     * IIIF Presentation 3.0 mutually exclusive behavior groups.
     *
     * @var list<list<string>>
     */
    private const DISJOINT_BEHAVIORS = [
        ['auto-advance', 'no-auto-advance'],
        ['repeat', 'no-repeat'],
        ['unordered', 'individuals', 'continuous', 'paged'],
        ['facing-pages', 'non-paged'],
        ['multi-part', 'together'],
        ['sequence', 'thumbnail-nav', 'no-nav'],
    ];

    /** @var list<Rule> */
    private array $rules = [];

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
        /** @var list<Violation> $violations */
        $violations = [];
        if ($resource instanceof SearchResponse) {
            // A search response is valid when each annotation it returns is.
            foreach ($resource->getResults() as $i => $annotation) {
                $this->visit($annotation, "items[$i]", $manifest, $violations);
            }
        } else {
            $this->visit($resource, '', $manifest, $violations);
        }

        return $violations;
    }

    /**
     * True if there are no errors (warnings are allowed).
     */
    public function isValid(Resource|SearchResponse $resource, ?Manifest $manifest = null): bool
    {
        foreach ($this->validate($resource, $manifest) as $violation) {
            if ($violation->isError()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Violation> $violations
     */
    private function visit(Resource $resource, string $path, ?Manifest $manifest, array &$violations): void
    {
        $this->checkCommon($resource, $path, $manifest, $violations);

        if ($resource instanceof Collection) {
            $this->checkCollection($resource, $path, $manifest, $violations);
        } elseif ($resource instanceof Manifest) {
            $this->checkManifest($resource, $path, $violations);
        } elseif ($resource instanceof Canvas) {
            $this->checkCanvas($resource, $path, $manifest, $violations);
        } elseif ($resource instanceof AnnotationPage) {
            $this->checkAnnotationPage($resource, $path, $manifest, $violations);
        } elseif ($resource instanceof Range) {
            $this->checkRange($resource, $path, $manifest, $violations);
        } elseif ($resource instanceof Annotation) {
            $this->checkAnnotation($resource, $path, $manifest, $violations);
        }

        foreach ($this->rules as $rule) {
            foreach ($rule->check($resource, $path) as $violation) {
                $violations[] = $violation;
            }
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkCommon(Resource $resource, string $path, ?Manifest $manifest, array &$violations): void
    {
        $id = $resource->getId();
        if ($id === null) {
            if (!$resource instanceof AnnotationPage) {
                $violations[] = Violation::error($path, sprintf('%s must have an id', $resource->getType()), 'id-required');
            }
        } elseif (!self::isHttpUri($id)) {
            $violations[] = Violation::error(self::join($path, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $id), 'id-uri');
        }

        $this->checkBehaviors($resource, $path, $violations);

        foreach ([
            'homepage' => $resource->getHomepages(),
            'seeAlso' => $resource->getSeeAlso(),
            'rendering' => $resource->getRenderings(),
            'partOf' => $resource->getPartOf(),
        ] as $property => $links) {
            foreach ($links as $i => $link) {
                $this->checkLink($link, self::join($path, sprintf('%s[%d]', $property, $i)), $violations);
            }
        }

        foreach ($resource->getProviders() as $i => $provider) {
            $this->checkProvider($provider, self::join($path, sprintf('provider[%d]', $i)), $manifest, $violations);
        }

        foreach ($resource->getServices() as $i => $service) {
            $this->checkService($service, self::join($path, sprintf('service[%d]', $i)), $violations);
        }

        foreach ($resource->getThumbnails() as $i => $thumbnail) {
            $this->visit($thumbnail, self::join($path, sprintf('thumbnail[%d]', $i)), $manifest, $violations);
        }

        foreach ($resource->getAnnotationPages() as $i => $page) {
            $pagePath = self::join($path, sprintf('annotations[%d]', $i));
            if ($page->getId() === null) {
                $violations[] = Violation::warning($pagePath, 'AnnotationPage has no id, so it can only be embedded, not referenced', 'page-id');
            }
            $this->visit($page, $pagePath, $manifest, $violations);
            foreach ($page->getItems() as $a => $annotation) {
                if ($annotation->hasMotivation(Motivation::Painting)) {
                    $violations[] = Violation::error(
                        self::join($pagePath, sprintf('items[%d].motivation', $a)),
                        'Annotations in `annotations` must not have motivation "painting"',
                        'non-painting-motivation',
                    );
                }
            }
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkBehaviors(Resource $resource, string $path, array &$violations): void
    {
        $behaviors = $resource->getBehaviors();
        if ($behaviors === []) {
            return;
        }
        $type = $resource->getType();
        $values = array_map(static fn (Behavior $b): string => $b->value, $behaviors);
        foreach ($values as $i => $value) {
            $allowed = self::BEHAVIOR_TARGETS[$value];
            if (!in_array($type, $allowed, true)) {
                $violations[] = Violation::error(
                    self::join($path, sprintf('behavior[%d]', $i)),
                    sprintf('Behavior "%s" is not valid on %s', $value, $type),
                    'behavior-target',
                );
            }
        }
        foreach (self::DISJOINT_BEHAVIORS as $group) {
            $present = array_values(array_intersect($values, $group));
            if (count($present) > 1) {
                $violations[] = Violation::error(
                    self::join($path, 'behavior'),
                    sprintf('Behaviors %s are mutually exclusive', implode(', ', array_map(static fn (string $v): string => '"' . $v . '"', $present))),
                    'behavior-disjoint',
                );
            }
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkProvider(Agent $agent, string $path, ?Manifest $manifest, array &$violations): void
    {
        if (!self::isHttpUri($agent->getId())) {
            $violations[] = Violation::error(self::join($path, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $agent->getId()), 'provider-uri');
        }
        if ($agent->getLabel()->isEmpty()) {
            $violations[] = Violation::error(self::join($path, 'label'), 'Provider Agent must have a label', 'provider-label');
        }
        foreach ($agent->getHomepages() as $i => $link) {
            $this->checkLink($link, self::join($path, sprintf('homepage[%d]', $i)), $violations);
        }
        foreach ($agent->getSeeAlso() as $i => $link) {
            $this->checkLink($link, self::join($path, sprintf('seeAlso[%d]', $i)), $violations);
        }
        foreach ($agent->getLogos() as $i => $logo) {
            $this->visit($logo, self::join($path, sprintf('logo[%d]', $i)), $manifest, $violations);
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkService(Service $service, string $path, array &$violations): void
    {
        if (!self::isHttpUri($service->getId())) {
            $violations[] = Violation::error(self::join($path, 'id'), sprintf('Service id "%s" must be an absolute http(s) URI', $service->getId()), 'service-uri');
        }
        foreach ($service->getServices() as $i => $nested) {
            $this->checkService($nested, self::join($path, sprintf('service[%d]', $i)), $violations);
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkCollection(Collection $collection, string $path, ?Manifest $manifest, array &$violations): void
    {
        if ($collection->getLabel() === null || $collection->getLabel()->isEmpty()) {
            $violations[] = Violation::error(self::join($path, 'label'), 'Collection must have a label', 'collection-label');
        }
        foreach ($collection->getTopLevelServices() as $i => $service) {
            $this->checkService($service, self::join($path, sprintf('services[%d]', $i)), $violations);
        }
        foreach ($collection->getItems() as $i => $member) {
            $memberPath = self::join($path, sprintf('items[%d]', $i));
            if (!self::isHttpUri($member->getId())) {
                $violations[] = Violation::error(self::join($memberPath, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $member->getId()), 'id-uri');
            }
            if ($member->getLabel() === null || $member->getLabel()->isEmpty()) {
                $violations[] = Violation::warning(self::join($memberPath, 'label'), sprintf('%s has no label, so it is listed untitled', $member->getType()), 'collection-member-label');
            }
        }
        $this->checkCoverCanvas($collection->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'), $manifest, $violations);
        $this->checkCoverCanvas($collection->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'), $manifest, $violations);
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkManifest(Manifest $manifest, string $path, array &$violations): void
    {
        if ($manifest->getLabel() === null || $manifest->getLabel()->isEmpty()) {
            $violations[] = Violation::error(self::join($path, 'label'), 'Manifest must have a label', 'manifest-label');
        }
        if ($manifest->getItems() === []) {
            $violations[] = Violation::error(self::join($path, 'items'), 'Manifest must have at least one Canvas', 'manifest-items');
        }
        foreach ($manifest->getTopLevelServices() as $i => $service) {
            $this->checkService($service, self::join($path, sprintf('services[%d]', $i)), $violations);
        }
        /** @var array<string, true> $seenCanvasIds */
        $seenCanvasIds = [];
        foreach ($manifest->getItems() as $i => $canvas) {
            $canvasPath = self::join($path, sprintf('items[%d]', $i));
            $canvasId = $canvas->getId();
            if (isset($seenCanvasIds[$canvasId])) {
                $violations[] = Violation::error(self::join($canvasPath, 'id'), sprintf('Duplicate Canvas id "%s" in Manifest', $canvasId), 'duplicate-canvas-id');
            } else {
                $seenCanvasIds[$canvasId] = true;
            }
            $this->visit($canvas, $canvasPath, $manifest, $violations);
        }

        $start = $manifest->getStart();
        $startId = $start instanceof SpecificResource ? $start->getSourceId() : $start;
        if ($startId !== null && $manifest->canvas($startId) === null) {
            $violations[] = Violation::warning(self::join($path, 'start'), sprintf('start "%s" is not a Canvas in this Manifest', $startId), 'manifest-start');
        }

        $this->checkCoverCanvas($manifest->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'), $manifest, $violations);
        $this->checkCoverCanvas($manifest->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'), $manifest, $violations);

        /** @var array<string, true> $seenRangeIds */
        $seenRangeIds = [];
        foreach ($manifest->getStructures() as $i => $range) {
            $rangePath = self::join($path, sprintf('structures[%d]', $i));
            $this->checkUniqueRangeIds($range, $rangePath, $seenRangeIds, $violations);
            $this->visit($range, $rangePath, $manifest, $violations);
        }
    }

    /**
     * @param array<string, true> $seenRangeIds
     * @param list<Violation> $violations
     */
    private function checkUniqueRangeIds(Range $range, string $path, array &$seenRangeIds, array &$violations): void
    {
        $id = $range->getId();
        if (isset($seenRangeIds[$id])) {
            $violations[] = Violation::error(self::join($path, 'id'), sprintf('Duplicate Range id "%s" in Manifest structures', $id), 'duplicate-range-id');
        } else {
            $seenRangeIds[$id] = true;
        }
        foreach ($range->getItems() as $i => $item) {
            if ($item instanceof Range) {
                $this->checkUniqueRangeIds($item, self::join($path, sprintf('items[%d]', $i)), $seenRangeIds, $violations);
            }
        }
    }

    /**
     * Canvas references are checked against the Manifest when the Range is validated as part of one.
     *
     * @param list<Violation> $violations
     */
    private function checkRange(Range $range, string $path, ?Manifest $manifest, array &$violations): void
    {
        if ($range->getLabel() === null || $range->getLabel()->isEmpty()) {
            $violations[] = Violation::warning(self::join($path, 'label'), 'Range has no label, so it shows up untitled in a table of contents', 'range-label');
        }
        if ($range->getItems() === []) {
            $violations[] = Violation::error(self::join($path, 'items'), 'Range must have at least one item', 'range-items');
        }

        $start = $range->getStart();
        $startId = $start instanceof SpecificResource ? $start->getSourceId() : $start;
        if ($startId !== null) {
            if (!self::isHttpUri($startId)) {
                $violations[] = Violation::error(self::join($path, 'start'), sprintf('start "%s" must be an absolute http(s) URI', $startId), 'range-start-uri');
            } elseif ($manifest !== null && $manifest->canvas($startId) === null) {
                $violations[] = Violation::warning(self::join($path, 'start'), sprintf('start "%s" is not a Canvas in this Manifest', $startId), 'range-start');
            }
        }

        $supplementary = $range->getSupplementary();
        if ($supplementary !== null && !self::isHttpUri($supplementary->getId())) {
            $violations[] = Violation::error(self::join($path, 'supplementary.id'), sprintf('id "%s" must be an absolute http(s) URI', $supplementary->getId()), 'id-uri');
        }

        $this->checkCoverCanvas($range->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'), $manifest, $violations);
        $this->checkCoverCanvas($range->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'), $manifest, $violations);

        foreach ($range->getItems() as $i => $item) {
            $itemPath = self::join($path, sprintf('items[%d]', $i));
            if ($item instanceof Range) {
                $this->visit($item, $itemPath, $manifest, $violations);
            } elseif ($item instanceof SpecificResource) {
                $this->checkRangeCanvas($item->getSourceId() ?? '', self::join($itemPath, 'source'), $manifest, $violations);
            } else {
                $this->checkSegment($item, $itemPath, $manifest, $violations);
            }
        }
    }

    /**
     * @param list<Violation> $violations
     *
     * @return Canvas|null the Canvas, if the Range is being checked as part of a Manifest that has it
     */
    private function checkRangeCanvas(string $canvasId, string $path, ?Manifest $manifest, array &$violations): ?Canvas
    {
        if (!self::isHttpUri($canvasId)) {
            $violations[] = Violation::error($path, sprintf('id "%s" must be an absolute http(s) URI', $canvasId), 'range-canvas-uri');
        }
        if ($manifest === null) {
            return null;
        }
        $canvas = $manifest->canvas($canvasId);
        if ($canvas === null) {
            $violations[] = Violation::error($path, sprintf('"%s" is not a Canvas in this Manifest', $canvasId), 'range-canvas');
        }

        return $canvas;
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkSegment(CanvasSegment $segment, string $path, ?Manifest $manifest, array &$violations): void
    {
        $canvas = $this->checkRangeCanvas($segment->canvasId, self::join($path, 'id'), $manifest, $violations);
        if ($canvas === null) {
            return;
        }
        if ($segment->start === null && $segment->end === null) {
            return;
        }
        $duration = $canvas->getDuration();
        if ($duration === null) {
            $violations[] = Violation::error(self::join($path, 'id'), sprintf('Canvas "%s" has no duration, so a time segment of it is meaningless', $segment->canvasId), 'range-time');
        } elseif (max($segment->start ?? 0.0, $segment->end ?? 0.0) > $duration) {
            $violations[] = Violation::warning(self::join($path, 'id'), sprintf('Segment "%s" runs past the Canvas duration (%s)', $segment->getId(), (string) $duration), 'range-time');
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkCanvas(Canvas $canvas, string $path, ?Manifest $manifest, array &$violations): void
    {
        $hasDimensions = $canvas->getWidth() !== null && $canvas->getHeight() !== null;
        $hasDuration = $canvas->getDuration() !== null;

        if (!$hasDimensions && !$hasDuration) {
            $violations[] = Violation::error($path, 'Canvas must have width and height, or a duration (or both)', 'canvas-extent');
        }

        foreach ($canvas->getItems() as $p => $page) {
            $pagePath = self::join($path, sprintf('items[%d]', $p));
            $this->visit($page, $pagePath, $manifest, $violations);

            foreach ($page->getItems() as $a => $annotation) {
                if (!$annotation->hasMotivation(Motivation::Painting)) {
                    $violations[] = Violation::error(
                        self::join($pagePath, sprintf('items[%d].motivation', $a)),
                        'Annotations in Canvas `items` must have motivation "painting"',
                        'painting-motivation',
                    );
                }
                foreach ($annotation->getBodies() as $b => $body) {
                    $bodyPath = self::join($pagePath, sprintf('items[%d].body', $a) . (count($annotation->getBodies()) > 1 ? sprintf('[%d]', $b) : ''));
                    foreach ($body instanceof Choice ? $body->getItems() : [$body] as $content) {
                        if ($content instanceof SpecificResource) {
                            $source = $content->getSource();
                            if ($source instanceof ContentResource) {
                                $this->checkPaintedContent($source, self::join($bodyPath, 'source'), $hasDimensions, $hasDuration, $violations);
                            }
                        } elseif ($content instanceof ContentResource) {
                            $this->checkPaintedContent($content, $bodyPath, $hasDimensions, $hasDuration, $violations);
                        }
                    }
                }
            }
        }

        $this->checkCoverCanvas($canvas->getPlaceholderCanvas(), self::join($path, 'placeholderCanvas'), $manifest, $violations);
        $this->checkCoverCanvas($canvas->getAccompanyingCanvas(), self::join($path, 'accompanyingCanvas'), $manifest, $violations);
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkPaintedContent(ContentResource $content, string $path, bool $canvasHasDimensions, bool $canvasHasDuration, array &$violations): void
    {
        if ($content instanceof UnsizedImage) {
            $violations[] = Violation::error($path, 'An Image painted on a Canvas must have width and height; use Image::create()', 'painted-image-size');
        }
        if ($content instanceof Spatial && !$canvasHasDimensions) {
            $violations[] = Violation::error($path, sprintf('A Canvas painted with %s must have width and height', $content->getType()), 'canvas-dimensions');
        }
        if ($content instanceof Temporal && !$canvasHasDuration) {
            $violations[] = Violation::error($path, sprintf('A Canvas painted with %s must have a duration', $content->getType()), 'canvas-duration');
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkCoverCanvas(?Canvas $cover, string $path, ?Manifest $manifest, array &$violations): void
    {
        if ($cover === null) {
            return;
        }
        if ($cover->getPlaceholderCanvas() !== null || $cover->getAccompanyingCanvas() !== null) {
            $violations[] = Violation::error($path, 'A placeholderCanvas or accompanyingCanvas must not have its own placeholderCanvas or accompanyingCanvas', 'cover-nesting');
        }
        $this->visit($cover, $path, $manifest, $violations);
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkAnnotationPage(AnnotationPage $page, string $path, ?Manifest $manifest, array &$violations): void
    {
        foreach ($page->getItems() as $i => $annotation) {
            $this->visit($annotation, self::join($path, sprintf('items[%d]', $i)), $manifest, $violations);
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkAnnotation(Annotation $annotation, string $path, ?Manifest $manifest, array &$violations): void
    {
        if ($annotation->getMotivations() === []) {
            $violations[] = Violation::error(self::join($path, 'motivation'), 'Annotation must have a motivation', 'annotation-motivation');
        }
        if ($annotation->getTargets() === []) {
            $violations[] = Violation::error(self::join($path, 'target'), 'Annotation must have a target', 'annotation-target');
        }
        foreach ($annotation->getTargets() as $i => $target) {
            $targetId = match (true) {
                is_string($target) => $target,
                $target instanceof SpecificResource => $target->getSourceId(),
                $target instanceof Reference => $target->id,
                default => null,
            };
            if ($targetId !== null && !self::isHttpUri($targetId)) {
                $violations[] = Violation::error(self::join($path, sprintf('target[%d]', $i)), sprintf('target "%s" must be an absolute http(s) URI', $targetId), 'annotation-target-uri');
            }
        }

        $canonical = $annotation->getCanonical();
        if ($canonical !== null && !self::isHttpUri($canonical)) {
            $violations[] = Violation::error(self::join($path, 'canonical'), sprintf('canonical "%s" must be an absolute http(s) URI', $canonical), 'annotation-canonical-uri');
        }
        foreach ($annotation->getVia() as $i => $via) {
            if (!self::isHttpUri($via)) {
                $violations[] = Violation::error(self::join($path, sprintf('via[%d]', $i)), sprintf('via "%s" must be an absolute http(s) URI', $via), 'annotation-via-uri');
            }
        }

        $bodies = $annotation->getBodies();
        if ($bodies === [] && $annotation->getBodyValue() === null) {
            foreach ($annotation->getMotivations() as $motivation) {
                if (in_array($motivation, self::BODY_REQUIRED, true)) {
                    $violations[] = Violation::error(self::join($path, 'body'), sprintf('A %s annotation must have a body', $motivation->value), 'annotation-body');
                    break;
                }
            }
        }
        // A link may also say what it is in text (IIIF Cookbook recipe 0022), but it goes to one place.
        $linked = array_filter($bodies, static fn (Body $b): bool => !$b instanceof TextualBody && !$b instanceof Choice);
        if (count($linked) > 1 && $annotation->getMotivations() === [Motivation::Linking]) {
            $violations[] = Violation::error(self::join($path, 'body'), sprintf('A linking annotation must link to one resource, %d given; use one annotation per link', count($linked)), 'annotation-linking-body');
        }

        $supplementing = $annotation->hasMotivation(Motivation::Supplementing);
        foreach ($bodies as $i => $body) {
            $bodyPath = self::join($path, 'body' . (count($bodies) > 1 ? sprintf('[%d]', $i) : ''));
            if ($body instanceof Choice) {
                $this->checkChoice($body, $bodyPath, $manifest, $violations);
            } elseif ($body instanceof ContentResource) {
                $this->visit($body, $bodyPath, $manifest, $violations);
            } elseif ($body instanceof SpecificResource && $body->getSource() instanceof ContentResource) {
                $this->visit($body->getSource(), self::join($bodyPath, 'source'), $manifest, $violations);
            }
            if ($supplementing && ($body instanceof Choice || $body instanceof ContentResource)) {
                $this->checkSupplementLanguages($body, $bodyPath, $violations);
            }
        }
    }

    /**
     * Captions and transcripts need a language so viewers can label them and pick one.
     *
     * @param list<Violation> $violations
     */
    private function checkSupplementLanguages(ContentResource|Choice $body, string $path, array &$violations): void
    {
        $isChoice = $body instanceof Choice;
        foreach ($isChoice ? $body->getItems() : [$body] as $i => $content) {
            if ($content instanceof Text && $content->getLanguages() === []) {
                $violations[] = Violation::warning(
                    $isChoice ? self::join($path, sprintf('items[%d]', $i)) : $path,
                    'Captions or transcript file has no language; viewers can\'t label it or offer a choice',
                    'supplement-language',
                );
            }
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkChoice(Choice $choice, string $path, ?Manifest $manifest, array &$violations): void
    {
        $items = $choice->getItems();
        if ($items === []) {
            $violations[] = Violation::error($path, 'Choice must have at least one item', 'choice-items');

            return;
        }
        $types = array_unique(array_map(static fn (ContentResource|TextualBody $c): string => $c->getType(), $items));
        if (count($types) > 1) {
            $violations[] = Violation::warning($path, sprintf('Choice mixes content types (%s); clients may only offer one kind', implode(', ', $types)), 'choice-kinds');
        }
        foreach ($items as $i => $item) {
            if ($item instanceof ContentResource) {
                $this->visit($item, self::join($path, sprintf('items[%d]', $i)), $manifest, $violations);
            }
        }
    }

    /**
     * @param list<Violation> $violations
     */
    private function checkLink(LinkedResource $link, string $path, array &$violations): void
    {
        if (!self::isHttpUri($link->id)) {
            $violations[] = Violation::error(self::join($path, 'id'), sprintf('id "%s" must be an absolute http(s) URI', $link->id), 'link-uri');
        }
    }

    private static function isHttpUri(string $value): bool
    {
        return preg_match('~^https?://~i', $value) === 1
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && preg_match('/[\x00-\x20\x7F<>"\x27\\\\]/', $value) !== 1;
    }

    private static function join(string $path, string $segment): string
    {
        return $path === '' ? $segment : $path . '.' . $segment;
    }
}
