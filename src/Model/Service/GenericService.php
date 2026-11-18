<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

/**
 * Any other service, described by its type and optional profile plus setExtra() properties.
 */
final class GenericService extends AbstractService
{
    private function __construct(string $id, private readonly string $type, private readonly ?string $profile)
    {
        parent::__construct($id);
    }

    public static function create(string $id, string $type, ?string $profile = null): self
    {
        return new self($id, $type, $profile);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }
}
