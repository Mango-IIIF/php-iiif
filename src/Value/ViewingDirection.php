<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

enum ViewingDirection: string
{
    case LeftToRight = 'left-to-right';
    case RightToLeft = 'right-to-left';
    case TopToBottom = 'top-to-bottom';
    case BottomToTop = 'bottom-to-top';
}
