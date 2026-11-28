<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Exception;

final class ExternalManifestException extends MappingException
{
    public function __construct(public readonly string $uri)
    {
        parent::__construct(sprintf('This entity uses the external manifest "%s"', $uri));
    }
}
