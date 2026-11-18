<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;

final class Sound extends ContentResource implements Temporal
{
    private float $duration;

    private function __construct(string $id, string $format, float $duration)
    {
        parent::__construct($id, $format);
        $this->duration = Measure::positiveFloat('Sound', 'duration', $duration);
    }

    public static function create(string $id, string $format, float $duration): self
    {
        return new self($id, $format, $duration);
    }

    /**
     * For values that may be null (e.g. from a database). Throws one exception listing everything missing.
     *
     * @throws IncompleteResourceException
     */
    public static function fromNullable(string $id, ?string $format, ?float $duration): self
    {
        if ($format === null || $duration === null) {
            IncompleteResourceException::assertComplete('Sound', $id, ['format' => $format, 'duration' => $duration]);
        }

        return new self($id, (string) $format, (float) $duration);
    }

    public function getType(): string
    {
        return 'Sound';
    }

    public function getDuration(): float
    {
        return $this->duration;
    }

    public function setDuration(float $duration): self
    {
        $this->duration = Measure::positiveFloat('Sound', 'duration', $duration);

        return $this;
    }
}
