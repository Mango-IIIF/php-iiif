<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation;

enum Motivation: string
{
    // IIIF
    case Painting = 'painting';
    case Supplementing = 'supplementing';

    // W3C Web Annotation
    case Assessing = 'assessing';
    case Bookmarking = 'bookmarking';
    case Classifying = 'classifying';
    case Commenting = 'commenting';
    case Describing = 'describing';
    case Editing = 'editing';
    case Highlighting = 'highlighting';
    case Identifying = 'identifying';
    case Linking = 'linking';
    case Moderating = 'moderating';
    case Questioning = 'questioning';
    case Replying = 'replying';
    case Tagging = 'tagging';

    // IIIF Content Search 2
    case Contextualizing = 'contextualizing';
}
