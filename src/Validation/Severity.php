<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Validation;

enum Severity
{
    /** The output would not be valid IIIF. */
    case Error;

    /** Valid, but probably not what was intended. */
    case Warning;
}
