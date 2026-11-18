<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;

final class Video extends ContentResource implements Spatial, Temporal
{
    /** @var positive-int */
    private int $width;
    /** @var positive-int */
    private int $height;
    private float $duration;

    private function __construct(string $id, string $format, int $width, int $height, float $duration)
    {
        parent::__construct($id, $format);
        $this->width = Measure::positiveInt('Video', 'width', $width);
        $this->height = Measure::positiveInt('Video', 'height', $height);
        $this->duration = Measure::positiveFloat('Video', 'duration', $duration);
    }

    /**
     * Width, height and duration are all required: a Video can't be painted on a Canvas without them.
     */
    public static function create(string $id, string $format, int $width, int $height, float $duration): self
    {
        return new self($id, $format, $width, $height, $duration);
    }

    /**
     * For values that may be null (e.g. from a database or a video host's API).
     * Throws one exception listing everything missing, e.g. "Video … is missing: height, duration".
     *
     * @throws IncompleteResourceException
     */
    public static function fromNullable(string $id, ?string $format, ?int $width, ?int $height, ?float $duration): self
    {
        if ($format === null || $width === null || $height === null || $duration === null) {
            IncompleteResourceException::assertComplete('Video', $id, [
                'format' => $format,
                'width' => $width,
                'height' => $height,
                'duration' => $duration,
            ]);
        }

        return new self($id, (string) $format, (int) $width, (int) $height, (float) $duration);
    }

    /**
     * A video whose size is unknown, for a Canvas with only a duration (IIIF Cookbook recipe 0015).
     */
    public static function withoutDimensions(string $id, string $format, float $duration): UnsizedVideo
    {
        return UnsizedVideo::create($id, $format, $duration);
    }

    public function getType(): string
    {
        return 'Video';
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getDuration(): float
    {
        return $this->duration;
    }

    public function setDimensions(int $width, int $height): self
    {
        $this->width = Measure::positiveInt('Video', 'width', $width);
        $this->height = Measure::positiveInt('Video', 'height', $height);

        return $this;
    }

    public function setDuration(float $duration): self
    {
        $this->duration = Measure::positiveFloat('Video', 'duration', $duration);

        return $this;
    }
}
