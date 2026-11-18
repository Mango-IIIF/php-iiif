<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

interface Service
{
    public function getId(): string;

    public function getType(): string;

    public function addService(Service $service): static;

    /**
     * @return list<Service>
     */
    public function getServices(): array;
}
