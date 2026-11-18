<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

/**
 * An Image without known dimensions, for thumbnails and logos only.
 *
 * It is deliberately not Spatial, so it can't be passed to Canvas::forContent().
 * Create it with Image::withoutDimensions().
 */
final class UnsizedImage extends ContentResource
{
    public static function create(string $id, ?string $format = null): self
    {
        return new self($id, $format);
    }

    public function getType(): string
    {
        return 'Image';
    }
}
