<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping\Resolver;

use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\Rights;

final readonly class RightsResult
{
    private function __construct(private ?Rights $rights, private ?LanguageMap $statement)
    {
    }

    public static function uri(Rights $rights): self
    {
        return new self($rights, null);
    }

    public static function statement(LanguageMap $statement): self
    {
        return new self(null, $statement);
    }

    public static function both(Rights $rights, LanguageMap $statement): self
    {
        return new self($rights, $statement);
    }

    public static function none(): self
    {
        return new self(null, null);
    }

    public function getRights(): ?Rights
    {
        return $this->rights;
    }

    public function getStatement(): ?LanguageMap
    {
        return $this->statement;
    }
}
