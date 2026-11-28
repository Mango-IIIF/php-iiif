<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Exception\ExternalManifestException;
use Pcw\Iiif\Presentation\Exception\MappingException;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResult;
use Pcw\Iiif\Presentation\Mapping\Resolver\RightsResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\TermResolver;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Spatial;
use Pcw\Iiif\Presentation\Model\Content\Temporal;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Validation\Violation;
use Pcw\Iiif\Presentation\Value\LanguageMap;

/**
 * Maps normalized entity arrays to editable Manifest models using site-supplied resolvers.
 *
 * @phpstan-import-type Entity from ResourceMapping
 * @phpstan-import-type Translations from ResourceMapping
 */
final class ManifestMapper
{
    private readonly ResourceMapping $fields;

    public function __construct(
        private readonly IdStrategy $ids,
        private readonly MappingConfig $config,
        MediaResolver $media,
        ?TermResolver $terms = null,
        private readonly ?RightsResolver $rights = null,
    ) {
        $this->fields = new ResourceMapping($config, $media, $terms);
    }

    /** @param Entity $entity */
    public function map(array $entity): Manifest
    {
        return $this->build($entity, []);
    }

    /** @param Translations $translations */
    public function mapTranslations(array $translations): Manifest
    {
        $this->fields->resetIssues();
        if ($translations === []) {
            throw new MappingException('At least one entity translation is required');
        }
        foreach (array_keys($translations) as $language) {
            LanguageMap::assertLanguage($language);
        }
        $primary = $this->config->language() ?? array_key_first($translations);

        return $this->build($translations[$primary] ?? reset($translations), $translations);
    }

    /** @param Entity $entity */
    public function hasExternalManifest(array $entity): bool
    {
        return $this->externalManifestUri($entity) !== null;
    }

    /** @param Entity $entity */
    public function externalManifestUri(array $entity): ?string
    {
        return $this->fields->externalManifestUri($entity);
    }

    /** @return list<Violation> */
    public function issues(): array
    {
        return $this->fields->issues();
    }

    /**
     * @param Entity $entity
     * @internal Used to match collection member entities to the configured reference field.
     */
    public function itemId(array $entity): string
    {
        return $this->fields->itemId($entity);
    }

    /**
     * @param Entity $entity
     * @internal Maps the abbreviated entry used by collections without building the member's canvases.
     */
    public function mapReference(array $entity): ManifestReference
    {
        $this->fields->resetIssues();
        $uri = $this->externalManifestUri($entity) ?? $this->ids->manifest($this->itemId($entity));
        $member = ManifestReference::create($uri);
        $this->fields->describeReference($member, $entity);
        if ($member->getThumbnails() !== []) {
            return $member;
        }
        $cover = $this->fields->image($entity, $this->config->fields()['coverImage'] ?? null);
        if ($cover !== null) {
            return $member->addThumbnail($cover);
        }
        foreach ($this->canvasMedia($entity) as $result) {
            if ($result->thumbnail !== null) {
                $member->addThumbnail($result->thumbnail);
            }

            return $member;
        }
        foreach ($this->documentMedia($entity) as $document) {
            if ($document['paint']) {
                if ($document['media']->thumbnail !== null) {
                    $member->addThumbnail($document['media']->thumbnail);
                }
                break;
            }
        }

        return $member;
    }

    /**
     * @param Entity $entity
     * @param Translations $translations
     */
    private function build(array $entity, array $translations): Manifest
    {
        $this->fields->resetIssues();
        if (($external = $this->externalManifestUri($entity)) !== null) {
            throw new ExternalManifestException($external);
        }
        $item = $this->itemId($entity);
        $manifest = Manifest::create($this->ids->manifest($item));
        $this->fields->describe($manifest, $entity, $translations, $this->rights?->resolve($entity));

        $cover = $this->fields->image($entity, $this->config->fields()['coverImage'] ?? null);
        foreach ($this->canvasMedia($entity) as $path => $result) {
            $canvas = $this->canvas($manifest, $item, $path, $result);
            $this->applyCover($canvas, $result, $cover instanceof Image ? $cover : null);
        }
        $onlyDocuments = $manifest->getItems() === [];
        foreach ($this->documentMedia($entity) as $path => ['media' => $result, 'paint' => $paint]) {
            foreach (self::contents($result) as $content) {
                if (!$content instanceof ContentResource) {
                    throw new MappingException($path . ' must resolve to downloadable content');
                }
                $manifest->addRendering(
                    $content->getId(),
                    $content->getLabel() ?? $content->getId(),
                    $content->getFormat() ?? 'application/octet-stream',
                    $content->getType(),
                    $content->getLanguages()[0] ?? null,
                    $content->getProfile(),
                );
            }
            if ($onlyDocuments && $paint) {
                $this->canvas($manifest, $item, $path, $result);
            }
        }
        if ($manifest->getItems() === []) {
            throw new MappingException(sprintf('Item "%s" has no mappable canvases', $item));
        }
        $thumbnail = $cover ?? ($manifest->getItems()[0]->getThumbnails()[0] ?? null);
        if ($manifest->getThumbnails() === [] && $thumbnail !== null) {
            $manifest->addThumbnail($thumbnail);
        }
        $this->search($manifest, $item);
        $extra = $this->config->extraMapping();
        if ($extra !== null) {
            $extra($manifest, $entity);
        }

        return $manifest;
    }

    /**
     * @param Entity $entity
     * @return iterable<string, MediaResult>
     */
    private function canvasMedia(array $entity): iterable
    {
        foreach ($this->config->canvasFields() as $field) {
            yield from $this->fields->resolveMedia($entity, $field);
        }
    }

    /**
     * @param Entity $entity
     * @return iterable<string, array{media: MediaResult, paint: bool}>
     */
    private function documentMedia(array $entity): iterable
    {
        foreach ($this->config->documentFields() as $mapping) {
            foreach ($this->fields->resolveMedia($entity, $mapping['field']) as $path => $media) {
                yield $path => ['media' => $media, 'paint' => $mapping['paintWhenAlone']];
            }
        }
    }

    private function canvas(Manifest $manifest, string $item, string $path, MediaResult $media): Canvas
    {
        $id = $this->ids->canvas($item, $media->key);
        if ($manifest->canvas($id) !== null) {
            throw new MappingException("$path resolves to a duplicate Canvas ID: $id");
        }

        $content = $media->content;
        $width = $media->width;
        $height = $media->height;
        $hasExtent = false;
        foreach (self::contents($media) as $part) {
            if ($part instanceof Spatial || $part instanceof Temporal) {
                $hasExtent = true;
                break;
            }
        }
        if ($content instanceof Spatial || $content instanceof Temporal || ($content instanceof Choice && $hasExtent)) {
            $canvas = Canvas::forContent($id, $content);
            if ($width !== null && $height !== null) {
                $canvas->setDimensions($width, $height);
            }
        } else {
            if ($media->thumbnail instanceof Image) {
                $width ??= $media->thumbnail->getWidth();
                $height ??= $media->thumbnail->getHeight();
            }
            if ($width === null || $height === null) {
                throw new MappingException("$path needs canvas dimensions or duration");
            }
            $canvas = Canvas::create($id, $width, $height)->paint($content);
        }

        if ($content instanceof ContentResource && $content->getLabel() !== null) {
            $canvas->setLabel($content->getLabel());
        }
        if ($media->thumbnail !== null) {
            $canvas->addThumbnail($media->thumbnail);
        }
        $manifest->addItem($canvas);

        return $canvas;
    }

    private function applyCover(Canvas $canvas, MediaResult $media, ?Image $cover): void
    {
        $first = self::contents($media)[0] ?? null;
        if ($first?->getType() === 'Sound' && $cover !== null) {
            $canvas->setAccompanyingImage($cover);
            if ($this->config->audioPlaceholder()) {
                $canvas->setPlaceholderImage($cover);
            }
        }
        if ($first?->getType() === 'Video') {
            $poster = $cover ?? ($media->thumbnail instanceof Image ? $media->thumbnail : null);
            $canvas->setPlaceholderImage($poster);
        }
    }

    /** @return list<\Pcw\Iiif\Presentation\Annotation\Body\TextualBody|ContentResource> */
    private static function contents(MediaResult $media): array
    {
        return $media->content instanceof Choice ? $media->content->getItems() : [$media->content];
    }

    private function search(Manifest $manifest, string $item): void
    {
        $settings = $this->config->searchSettings();
        if ($settings === null) {
            return;
        }
        $url = $settings['url'] === null
            ? ($this->ids instanceof PublishingIdStrategy ? $this->ids->search($item) : $manifest->getId() . '/search')
            : str_replace('{item}', rawurlencode($item), $settings['url']);
        $autocomplete = null;
        if ($settings['autocomplete']) {
            $autocomplete = $settings['autocompleteUrl'] === null
                ? ($this->ids instanceof PublishingIdStrategy ? $this->ids->autocomplete($item) : $manifest->getId() . '/autocomplete')
                : str_replace('{item}', rawurlencode($item), $settings['autocompleteUrl']);
        }
        $manifest->setSearchService($url, $autocomplete);
    }
}
