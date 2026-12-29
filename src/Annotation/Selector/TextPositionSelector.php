<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A range of text selected by character offsets from the start of the text (W3C Web Annotation).
 */
final class TextPositionSelector implements Selector
{
    use RefinableSelector;

    private function __construct(
        private readonly int $start,
        private readonly int $end,
    ) {
    }

    /**
     * @param int $start 0-based inclusive start character offset
     * @param int $end exclusive end character offset, >= $start
     */
    public static function create(int $start, int $end): self
    {
        if ($start < 0 || $end < $start) {
            throw new InvalidArgumentException(sprintf('TextPositionSelector needs 0 <= start <= end, %d..%d given', $start, $end));
        }

        return new self($start, $end);
    }

    public function getStart(): int
    {
        return $this->start;
    }

    public function getEnd(): int
    {
        return $this->end;
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy([
            'type' => 'TextPositionSelector',
            'start' => $this->start,
            'end' => $this->end,
        ]);
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
