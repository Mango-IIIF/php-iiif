<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

/**
 * Selects the content between a startSelector and an endSelector (W3C Web Annotation).
 */
final class RangeSelector implements Selector
{
    use RefinableSelector;

    private function __construct(
        private readonly Selector $startSelector,
        private readonly Selector $endSelector,
    ) {
    }

    public static function create(Selector $startSelector, Selector $endSelector): self
    {
        return new self($startSelector, $endSelector);
    }

    public function getStartSelector(): Selector
    {
        return $this->startSelector;
    }

    public function getEndSelector(): Selector
    {
        return $this->endSelector;
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy([
            'type' => 'RangeSelector',
            'startSelector' => $this->startSelector->toArray(),
            'endSelector' => $this->endSelector->toArray(),
        ]);
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
