<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

enum MissingLanguage: string
{
    case Omit = 'omit';
    case FallbackToNone = 'fallback-to-none';
}
