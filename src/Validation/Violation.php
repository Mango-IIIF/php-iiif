<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Validation;

final readonly class Violation
{
    /**
     * @param string $path location in the resource tree, e.g. "items[0].items[0].items[0].body"; "" is the root
     */
    public function __construct(
        public Severity $severity,
        public string $path,
        public string $message,
        public ?string $rule = null,
    ) {
    }

    public static function error(string $path, string $message, ?string $rule = null): self
    {
        return new self(Severity::Error, $path, $message, $rule);
    }

    public static function warning(string $path, string $message, ?string $rule = null): self
    {
        return new self(Severity::Warning, $path, $message, $rule);
    }

    public function isError(): bool
    {
        return $this->severity === Severity::Error;
    }
}
