<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

abstract class AbstractService implements Service
{
    /** @var list<Service> */
    private array $services = [];
    /** @var array<string, mixed> */
    private array $extra = [];

    protected function __construct(private readonly string $id)
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function addService(Service $service): static
    {
        $this->services[] = $service;

        return $this;
    }

    /**
     * @return list<Service>
     */
    public function getServices(): array
    {
        return $this->services;
    }

    /**
     * Additional properties written out unchanged; null removes one.
     */
    public function setExtra(string $property, mixed $value): static
    {
        if ($value === null) {
            unset($this->extra[$property]);
        } else {
            $this->extra[$property] = $value;
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }
}
