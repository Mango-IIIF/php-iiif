<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

/**
 * Content that always has a width and height (both > 0).
 */
interface Spatial
{
    public function getWidth(): int;

    public function getHeight(): int;
}
