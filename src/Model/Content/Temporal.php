<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

/**
 * Content that always has a duration in seconds (> 0).
 */
interface Temporal
{
    public function getDuration(): float;
}
