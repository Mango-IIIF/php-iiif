<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

/**
 * Picks out part of a SpecificResource's source: a region, a point, a shape or a stretch of time.
 */
interface Selector
{
    /**
     * The selector as JSON, e.g. ['type' => 'FragmentSelector', 'value' => 'xywh=0,0,10,10'].
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * The same selection as a URI fragment ("xywh=…", "t=…"), or null if there isn't one.
     */
    public function toFragment(): ?string;
}
