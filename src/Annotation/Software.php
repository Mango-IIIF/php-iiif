<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * The program that produced an annotation or body (W3C `generator`), e.g. the AI model that suggested a
 * transcription or an entity. Written as {"type": "Software", "name": …}.
 */
final class Software
{
    private function __construct(private readonly string $name, private readonly ?string $id)
    {
    }

    /**
     * @param string $name e.g. "claude-opus-5-5"
     * @param string|null $id an optional URI for the software
     */
    public static function create(string $name, ?string $id = null): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Software name must not be empty');
        }

        return new self($name, $id);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getId(): ?string
    {
        return $this->id;
    }
}
