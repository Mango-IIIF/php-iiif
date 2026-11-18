<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model;

use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;

/**
 * navDate, navPlace, placeholderCanvas and accompanyingCanvas: allowed on Collection, Manifest, Canvas and Range.
 */
trait NavigationProperties
{
    private ?NavDate $navDate = null;
    private ?NavPlace $navPlace = null;
    private ?Canvas $placeholderCanvas = null;
    private ?Canvas $accompanyingCanvas = null;

    public function setNavDate(?NavDate $navDate): static
    {
        $this->navDate = $navDate;

        return $this;
    }

    public function getNavDate(): ?NavDate
    {
        return $this->navDate;
    }

    /**
     * Where the resource is about, for showing it on a map. Adds the navPlace context.
     */
    public function setNavPlace(?NavPlace $navPlace): static
    {
        $this->navPlace = $navPlace;

        return $this;
    }

    public function getNavPlace(): ?NavPlace
    {
        return $this->navPlace;
    }

    /**
     * Shown before the main content, e.g. a poster image for video (IIIF Cookbook recipe 0013).
     * Must not have its own placeholder or accompanying canvas.
     */
    public function setPlaceholderCanvas(?Canvas $canvas): static
    {
        $this->placeholderCanvas = $canvas;

        return $this;
    }

    public function getPlaceholderCanvas(): ?Canvas
    {
        return $this->placeholderCanvas;
    }

    /**
     * Shown alongside the main content, e.g. a cover image while audio plays (IIIF Cookbook recipe 0014).
     * Must not have its own placeholder or accompanying canvas.
     */
    public function setAccompanyingCanvas(?Canvas $canvas): static
    {
        $this->accompanyingCanvas = $canvas;

        return $this;
    }

    public function getAccompanyingCanvas(): ?Canvas
    {
        return $this->accompanyingCanvas;
    }
}
