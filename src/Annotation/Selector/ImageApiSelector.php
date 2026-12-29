<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * IIIF Image API parameters applied to an image: a region, size, rotation, quality or format
 * (IIIF Cookbook recipes 0040, 0299 and 0326). Values use Image API syntax, e.g. region "0,0,100,100"
 * or rotation "90".
 */
final class ImageApiSelector implements Selector
{
    use RefinableSelector;

    private function __construct(
        private readonly ?string $region,
        private readonly ?string $size,
        private readonly ?string $rotation,
        private readonly ?string $quality,
        private readonly ?string $format,
    ) {
    }

    /**
     * At least one parameter is needed.
     */
    public static function create(
        ?string $region = null,
        ?string $size = null,
        ?string $rotation = null,
        ?string $quality = null,
        ?string $format = null,
    ): self {
        if ($region === null && $size === null && $rotation === null && $quality === null && $format === null) {
            throw new InvalidArgumentException('ImageApiSelector needs at least one of region, size, rotation, quality and format');
        }

        return new self($region, $size, $rotation, $quality, $format);
    }

    public function getRegion(): ?string
    {
        return $this->region;
    }

    public function getSize(): ?string
    {
        return $this->size;
    }

    public function getRotation(): ?string
    {
        return $this->rotation;
    }

    public function getQuality(): ?string
    {
        return $this->quality;
    }

    public function getFormat(): ?string
    {
        return $this->format;
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy(array_filter([
            'type' => 'ImageApiSelector',
            'region' => $this->region,
            'size' => $this->size,
            'rotation' => $this->rotation,
            'quality' => $this->quality,
            'format' => $this->format,
        ], static fn (?string $v): bool => $v !== null));
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
