<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Value\ViewingDirection;

/**
 * viewingDirection: allowed on Collection, Manifest and Range.
 */
trait ViewingDirectionProperty
{
    private ?ViewingDirection $viewingDirection = null;

    public function setViewingDirection(?ViewingDirection $direction): static
    {
        $this->viewingDirection = $direction;

        return $this;
    }

    public function getViewingDirection(): ?ViewingDirection
    {
        return $this->viewingDirection;
    }
}
