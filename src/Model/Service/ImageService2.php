<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

/**
 * A IIIF Image API 2 service. Image API 2 uses JSON-LD keywords, so it is written as
 * {"@id", "@type": "ImageService2", "profile": "http://iiif.io/api/image/2/level1.json", …}.
 */
final class ImageService2 extends ImageService
{
    public function getType(): string
    {
        return 'ImageService2';
    }

    /**
     * The Image API 2 profile URI, e.g. "http://iiif.io/api/image/2/level1.json".
     */
    public function getProfileUri(): string
    {
        return sprintf('http://iiif.io/api/image/2/%s.json', $this->getProfile());
    }
}
