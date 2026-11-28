<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping\Resolver;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\Choice;
use Pcw\Iiif\Presentation\Model\Content\ContentResource;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\UnsizedImage;

final readonly class MediaResult
{
    private function __construct(
        public int|string $key,
        public ContentResource|Choice $content,
        public Image|UnsizedImage|null $thumbnail,
        public ?int $width,
        public ?int $height,
    ) {
    }

    /**
     * The key is a stable identifier for the Canvas. Give width and height for content without
     * a mapped extent, e.g. the first page dimensions of a PDF.
     */
    public static function create(
        int|string $key,
        ContentResource|Choice $content,
        Image|UnsizedImage|null $thumbnail = null,
        ?int $width = null,
        ?int $height = null,
    ): self {
        if (trim((string) $key) === '') {
            throw new InvalidArgumentException('A media result needs a stable key');
        }
        if (($width === null) !== ($height === null) || ($width !== null && $width <= 0) || ($height !== null && $height <= 0)) {
            throw new InvalidArgumentException('Media width and height must be positive and given together');
        }

        return new self($key, $content, $thumbnail, $width, $height);
    }
}
