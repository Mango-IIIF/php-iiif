<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

/**
 * Shared immutable `refinedBy` handling for W3C Web Annotation selectors.
 */
trait RefinableSelector
{
    private ?Selector $refinedBy = null;

    public function getRefinedBy(): ?Selector
    {
        return $this->refinedBy;
    }

    public function withRefinedBy(?Selector $selector): static
    {
        $copy = clone $this;
        $copy->refinedBy = $selector;

        return $copy;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function appendRefinedBy(array $data): array
    {
        if ($this->refinedBy !== null) {
            $data['refinedBy'] = $this->refinedBy->toArray();
        }

        return $data;
    }
}
