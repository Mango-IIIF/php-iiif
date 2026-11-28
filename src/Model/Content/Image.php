<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;

final class Image extends ContentResource implements Spatial
{
    /** @var positive-int */
    private int $width;
    /** @var positive-int */
    private int $height;

    private function __construct(string $id, ?string $format, int $width, int $height)
    {
        parent::__construct($id, $format);
        $this->width = Measure::positiveInt('Image', 'width', $width);
        $this->height = Measure::positiveInt('Image', 'height', $height);
    }

    public static function create(string $id, ?string $format, int $width, int $height): self
    {
        return new self($id, $format, $width, $height);
    }

    /**
     * For values that may be null (e.g. from a database). Throws one exception listing everything missing.
     *
     * @throws IncompleteResourceException
     */
    public static function fromNullable(string $id, ?string $format, ?int $width, ?int $height): self
    {
        if ($format === null || $width === null || $height === null) {
            IncompleteResourceException::assertComplete('Image', $id, ['format' => $format, 'width' => $width, 'height' => $height]);
        }

        return new self($id, (string) $format, (int) $width, (int) $height);
    }

    /**
     * An image whose size is unknown, e.g. a thumbnail or logo from elsewhere, or an image in an
     * annotation body. It can't be painted on a Canvas (the validator reports an error if it is).
     * Leave out the format only if it really isn't known.
     */
    public static function withoutDimensions(string $id, ?string $format = null): UnsizedImage
    {
        return UnsizedImage::create($id, $format);
    }

    public function getType(): string
    {
        return 'Image';
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function setDimensions(int $width, int $height): self
    {
        $this->width = Measure::positiveInt('Image', 'width', $width);
        $this->height = Measure::positiveInt('Image', 'height', $height);

        return $this;
    }
}
