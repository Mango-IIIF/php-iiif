<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

enum TimeMode: string
{
    case Trim = 'trim';
    case Scale = 'scale';
    case Loop = 'loop';
}
