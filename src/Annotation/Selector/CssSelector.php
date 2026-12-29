<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * Selects part of a DOM/HTML/XML resource using a CSS selector string (W3C Web Annotation).
 */
final class CssSelector implements Selector
{
    use RefinableSelector;

    private function __construct(private readonly string $value)
    {
    }

    public static function create(string $value): self
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException('CssSelector value must not be empty');
        }

        return new self($value);
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy([
            'type' => 'CssSelector',
            'value' => $this->value,
        ]);
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
