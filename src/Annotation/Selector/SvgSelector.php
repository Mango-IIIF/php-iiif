<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A shape drawn in SVG, for regions that aren't rectangles (IIIF Cookbook recipe 0261).
 */
final class SvgSelector implements Selector
{
    use RefinableSelector;

    private function __construct(private readonly string $svg)
    {
    }

    /**
     * @param string $svg a well-formed SVG document
     */
    public static function create(string $svg): self
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $svg !== '' && $document->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $document->documentElement?->localName !== 'svg') {
            throw new InvalidArgumentException('SvgSelector needs a well-formed <svg> document');
        }

        return new self($svg);
    }

    public function getSvg(): string
    {
        return $this->svg;
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy(['type' => 'SvgSelector', 'value' => $this->svg]);
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
