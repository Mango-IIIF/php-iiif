<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

enum IncompleteMedia: string
{
    case Throw = 'throw';
    case Skip = 'skip';
}
