<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\Measure;

/**
 * A Canvas, or a stretch of time on one, listed in a Range.
 * Written as a Canvas reference whose id carries a media fragment, e.g. "…/canvas/1#t=0,302.05".
 */
final class CanvasSegment
{
    private function __construct(
        public readonly string $canvasId,
        public readonly ?float $start,
        public readonly ?float $end,
    ) {
    }

    /**
     * Without $start or $end the whole Canvas is meant. With only $start, the segment runs to the end.
     */
    public static function create(Canvas|string $canvas, ?float $start = null, ?float $end = null): self
    {
        if ($start !== null && ($start < 0 || !is_finite($start))) {
            throw new InvalidArgumentException(sprintf('Segment start must be 0 or more, %s given', (string) $start));
        }
        if ($end !== null && (!($end > ($start ?? 0.0)) || !is_finite($end))) {
            throw new InvalidArgumentException(sprintf('Segment end must be after its start, %s given', (string) $end));
        }

        return new self($canvas instanceof Canvas ? $canvas->getId() : $canvas, $start, $end);
    }

    /**
     * The Canvas id with a "#t=start,end" fragment, or the bare Canvas id for the whole Canvas.
     */
    public function getId(): string
    {
        if ($this->start === null && $this->end === null) {
            return $this->canvasId;
        }

        return $this->canvasId . '#t=' . Measure::seconds($this->start ?? 0.0) . ($this->end === null ? '' : ',' . Measure::seconds($this->end));
    }
}
