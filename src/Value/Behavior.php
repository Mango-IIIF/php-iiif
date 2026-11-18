<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

enum Behavior: string
{
    case AutoAdvance = 'auto-advance';
    case NoAutoAdvance = 'no-auto-advance';
    case Repeat = 'repeat';
    case NoRepeat = 'no-repeat';
    case Unordered = 'unordered';
    case Individuals = 'individuals';
    case Continuous = 'continuous';
    case Paged = 'paged';
    case FacingPages = 'facing-pages';
    case NonPaged = 'non-paged';
    case MultiPart = 'multi-part';
    case Together = 'together';
    case Sequence = 'sequence';
    case ThumbnailNav = 'thumbnail-nav';
    case NoNav = 'no-nav';
    case Hidden = 'hidden';
}
