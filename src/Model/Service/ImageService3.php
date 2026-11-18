<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

/**
 * A IIIF Image API 3 service, written as {"id", "type": "ImageService3", "profile": "level1", …}.
 */
final class ImageService3 extends ImageService
{
    public function getType(): string
    {
        return 'ImageService3';
    }
}
