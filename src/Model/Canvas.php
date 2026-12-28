<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Measure;
use Pcw\Iiif\Presentation\Model\Content\Spatial;
use Pcw\Iiif\Presentation\Model\Content\Temporal;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class Canvas extends Resource
{
    use NavigationProperties;

    private ?int $width = null;
    private ?int $height = null;
    private ?float $duration = null;
    /** @var list<AnnotationPage> */
    private array $items = [];

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /**
     * Width and height must be given together. A Canvas needs width/height, a duration, or both;
     * the validator reports a Canvas with neither.
     */
    public static function create(string $id, ?int $width = null, ?int $height = null, ?float $duration = null): self
    {
        $canvas = new self($id);
        if ($width !== null || $height !== null) {
            if ($width === null || $height === null) {
                throw new InvalidArgumentException('Canvas width and height must be given together');
            }
            $canvas->setDimensions($width, $height);
        }
        if ($duration !== null) {
            $canvas->setDuration($duration);
        }

        return $canvas;
    }

    /**
     * Creates a Canvas sized to the content (width/height and/or duration) and paints the content on it.
     *
     * Only content with known dimensions or duration is accepted, so the Canvas is always complete.
     */
    public static function forContent(
        string $id,
        (ContentResource&Spatial)|(ContentResource&Temporal)|Choice $content,
    ): self {
        [$width, $height, $duration] = self::extentOf($content);

        return self::create($id, $width, $height, $duration)->paint($content);
    }

    public function getType(): string
    {
        return 'Canvas';
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function setDimensions(int $width, int $height): self
    {
        $this->width = Measure::positiveInt('Canvas', 'width', $width);
        $this->height = Measure::positiveInt('Canvas', 'height', $height);

        return $this;
    }

    public function clearDimensions(): self
    {
        $this->width = null;
        $this->height = null;

        return $this;
    }

    public function getWidth(): ?int
    {
        return $this->width;
    }

    public function getHeight(): ?int
    {
        return $this->height;
    }

    public function setDuration(?float $duration): self
    {
        $this->duration = $duration === null ? null : Measure::positiveFloat('Canvas', 'duration', $duration);

        return $this;
    }

    public function getDuration(): ?float
    {
        return $this->duration;
    }

    /**
     * Paints content on the whole Canvas (or on $target), creating the painting AnnotationPage
     * and Annotation. Their IDs default to "{canvas}/page/painting" and "{canvas}/annotation/painting"
     * ("…/painting-2" etc. for further content).
     *
     * $pageId is only used when the first painting page is created. Content is usually a content
     * resource or Choice; a TextualBody paints text (IIIF Cookbook recipe 0561) and a SpecificResource
     * paints part of an image (recipe 0299).
     */
    public function paint(
        Body $content,
        ?string $annotationId = null,
        ?string $pageId = null,
        ?string $target = null,
    ): self {
        $count = count($this->paintingAnnotations()) + 1;
        $annotationId ??= $this->getId() . '/annotation/painting' . ($count > 1 ? '-' . $count : '');

        return $this->addPaintingAnnotation(
            Annotation::create($annotationId, Motivation::Painting)
                ->setBody($content)
                ->setTarget($target ?? $this->getId()),
            $pageId,
        );
    }

    /**
     * Adds a painting AnnotationPage directly to Canvas `items` (e.g. when preserving multiple
     * painting pages or an empty painting page during parsing).
     */
    public function addPaintingPage(AnnotationPage $page): self
    {
        $this->items[] = $page;

        return $this;
    }

    /**
     * Adds a fully built painting annotation (for when paint() isn't flexible enough).
     */
    public function addPaintingAnnotation(Annotation $annotation, ?string $pageId = null): self
    {
        if ($this->items === []) {
            $this->items[] = AnnotationPage::create($pageId ?? $this->getId() . '/page/painting');
        }
        $this->items[0]->addItem($annotation);

        return $this;
    }

    /**
     * The first painted body, or null if nothing is painted yet.
     */
    public function paintedContent(): ?Body
    {
        foreach ($this->paintingAnnotations() as $annotation) {
            foreach ($annotation->getBodies() as $body) {
                return $body;
            }
        }

        return null;
    }

    /**
     * @return list<AnnotationPage> the painting pages
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * @return list<Annotation>
     */
    public function paintingAnnotations(): array
    {
        $annotations = [];
        foreach ($this->items as $page) {
            foreach ($page->getItems() as $annotation) {
                $annotations[] = $annotation;
            }
        }

        return $annotations;
    }

    /**
     * Adds a supplementing annotation (captions, a transcript, …) to the Canvas's supplementing
     * AnnotationPage in `annotations`, "{canvas}/page/supplementing" by default. The page is created
     * on first use; later calls with the same $pageId add to it.
     */
    public function addSupplement(Annotation $annotation, ?string $pageId = null): self
    {
        $this->supplementingPage($pageId)->addItem($annotation);

        return $this;
    }

    /**
     * Timed text for audio or video (WebVTT captions, subtitles or a transcript) as a supplementing
     * annotation on the whole Canvas (IIIF Cookbook recipes 0219 and 0074).
     *
     * Give one file per language. Several files become a Choice, so viewers can offer a language
     * menu; give each one a language and a label. The annotation id defaults to
     * "{canvas}/annotation/transcript" ("…/transcript-2" etc. for further calls).
     *
     * Without $pageId, the annotation goes in a page "{canvas}/page/supplementing" that is always
     * embedded (AnnotationPage::embedded()), since nothing serves it at that URL. With $pageId,
     * the page follows SerializationOptions::$embedAnnotations unless you say otherwise.
     *
     * For a downloadable transcript that isn't timed (plain text, PDF), use addRendering() instead.
     *
     * @param Text|list<Text> $files at least one
     */
    public function addTranscript(Text|array $files, ?string $annotationId = null, ?string $pageId = null): self
    {
        $files = $files instanceof Text ? [$files] : $files;
        if ($files === []) {
            throw new InvalidArgumentException('addTranscript() needs at least one file');
        }
        $page = $this->supplementingPage($pageId);
        $annotationId ??= self::freeId(
            $this->getId() . '/annotation/transcript',
            array_map(static fn (Annotation $a): string => $a->getId(), $page->getItems()),
        );

        $body = count($files) === 1 ? $files[0] : array_reduce($files, static fn (Choice $choice, Text $file): Choice => $choice->addItem($file), Choice::create());
        $page->addItem(
            Annotation::create($annotationId, Motivation::Supplementing)
                ->setBody($body)
                ->setTarget($this->getId()),
        );

        return $this;
    }

    /**
     * @return list<Annotation> the supplementing annotations in `annotations`
     */
    public function supplementingAnnotations(): array
    {
        $annotations = [];
        foreach ($this->getAnnotationPages() as $page) {
            foreach ($page->getItems() as $annotation) {
                if ($annotation->hasMotivation(Motivation::Supplementing)) {
                    $annotations[] = $annotation;
                }
            }
        }

        return $annotations;
    }

    /**
     * A cover image shown while time-based content plays (IIIF Cookbook recipe 0014).
     * Builds an image Canvas "{canvas}/accompanying" sized to the image. Null removes it.
     *
     * @param LanguageInput|null $label
     */
    public function setAccompanyingImage(?Image $image, LanguageMap|string|array|null $label = null): self
    {
        return $this->setAccompanyingCanvas(
            $image === null ? null : self::forContent($this->getId() . '/accompanying', $image)->setLabel($label),
        );
    }

    /**
     * A cover or poster image shown before playback starts (IIIF Cookbook recipe 0013).
     * Builds an image Canvas "{canvas}/placeholder" sized to the image. Null removes it.
     *
     * @param LanguageInput|null $label
     */
    public function setPlaceholderImage(?Image $image, LanguageMap|string|array|null $label = null): self
    {
        return $this->setPlaceholderCanvas(
            $image === null ? null : self::forContent($this->getId() . '/placeholder', $image)->setLabel($label),
        );
    }

    /**
     * @return array{id: string, type: string}
     */
    public function reference(): array
    {
        return ['id' => $this->getId(), 'type' => 'Canvas'];
    }

    private function supplementingPage(?string $pageId): AnnotationPage
    {
        $generated = $pageId === null;
        $pageId ??= $this->getId() . '/page/supplementing';
        foreach ($this->getAnnotationPages() as $page) {
            if ($page->getId() === $pageId) {
                return $page;
            }
        }
        $page = AnnotationPage::create($pageId);
        if ($generated) {
            // A made-up ID that nobody serves, so the page has to travel inside the manifest.
            $page->embedded();
        }
        $this->addAnnotationPage($page);

        return $page;
    }

    /**
     * $base, or "$base-2", "$base-3", … whichever isn't taken yet.
     *
     * @param list<string> $taken
     */
    private static function freeId(string $base, array $taken): string
    {
        $id = $base;
        for ($n = 2; in_array($id, $taken, true); ++$n) {
            $id = $base . '-' . $n;
        }

        return $id;
    }

    /**
     * @return array{?int, ?int, ?float}
     */
    private static function extentOf(ContentResource|Choice $content): array
    {
        $items = $content instanceof Choice ? $content->getItems() : [$content];
        $width = $height = $duration = null;
        foreach ($items as $item) {
            if ($width === null && $item instanceof Spatial) {
                $width = $item->getWidth();
                $height = $item->getHeight();
            }
            if ($duration === null && $item instanceof Temporal) {
                $duration = $item->getDuration();
            }
        }
        if ($width === null && $duration === null) {
            throw new InvalidArgumentException('Canvas::forContent() needs content with dimensions or a duration; use Canvas::create() and paint() instead');
        }

        return [$width, $height, $duration];
    }
}
