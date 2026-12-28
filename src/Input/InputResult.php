<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Input;

use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Validation\Violation;

final readonly class InputResult
{
    /**
     * @param Collection|Range|list<Range>|null $resource
     * @param array<string, mixed>|list<array<string, mixed>>|null $data
     * @param list<Violation> $violations
     */
    public function __construct(
        public Collection|Range|array|null $resource,
        public ?array $data,
        public array $violations,
    ) {
    }

    public function isValid(): bool
    {
        foreach ($this->violations as $violation) {
            if ($violation->isError()) {
                return false;
            }
        }

        return true;
    }

    /** JSON for an API response, never for direct interpolation into HTML or JavaScript. */
    public function toJson(): string
    {
        if (!$this->isValid() || $this->data === null) {
            throw new \LogicException('Invalid input has no cleaned JSON');
        }

        return json_encode($this->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
