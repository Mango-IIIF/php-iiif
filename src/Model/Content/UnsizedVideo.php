<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

/**
 * A Video whose width and height are unknown, painted on a Canvas that only has a duration
 * (IIIF Cookbook recipe 0015). It is Temporal but deliberately not Spatial.
 * Create it with Video::withoutDimensions().
 */
final class UnsizedVideo extends ContentResource implements Temporal
{
    private float $duration;

    private function __construct(string $id, string $format, float $duration)
    {
        parent::__construct($id, $format);
        $this->duration = Measure::positiveFloat('Video', 'duration', $duration);
    }

    public static function create(string $id, string $format, float $duration): self
    {
        return new self($id, $format, $duration);
    }

    public function getType(): string
    {
        return 'Video';
    }

    public function getDuration(): float
    {
        return $this->duration;
    }

    public function setDuration(float $duration): self
    {
        $this->duration = Measure::positiveFloat('Video', 'duration', $duration);

        return $this;
    }
}
