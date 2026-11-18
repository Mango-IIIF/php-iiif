<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Body;

/**
 * Anything that can be an Annotation body: content resources (Image, Sound, Text, …), a Choice,
 * a TextualBody, a SpecificResource or a GeoJSON Feature.
 */
interface Body
{
    /**
     * The IIIF / W3C `type`, e.g. "TextualBody".
     */
    public function getType(): string;
}
