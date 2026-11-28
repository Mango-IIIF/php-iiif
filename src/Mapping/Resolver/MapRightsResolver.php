<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping\Resolver;

use Pcw\Iiif\Presentation\Mapping\FieldReader;

final class MapRightsResolver implements RightsResolver
{
    /** @param array<string, RightsResult> $map */
    private function __construct(
        private readonly string $field,
        private array $map,
        private readonly ?RightsResult $default,
    ) {
    }

    /** @param array<string, RightsResult> $map */
    public static function fromField(string $field, array $map, ?RightsResult $default = null): self
    {
        return new self($field, $map, $default);
    }

    public function with(string $code, RightsResult $result): self
    {
        $this->map[$code] = $result;

        return $this;
    }

    public function resolve(array $entity): RightsResult
    {
        $code = FieldReader::string($entity, $this->field);

        return ($code === null ? null : ($this->map[$code] ?? null)) ?? $this->default ?? RightsResult::none();
    }
}
