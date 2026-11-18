<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Serializer;

use Pcw\Iiif\Presentation\Model\Resource;
use Pcw\Iiif\Presentation\Search\SearchResponse;

interface SerializerInterface
{
    /**
     * Serialises a resource, or a Content Search response, as the top-level JSON-LD document (with
     * `@context`).
     */
    public function serialize(Resource|SearchResponse $resource, ?SerializationOptions $options = null): string;

    /**
     * The same as serialize(), as a PHP array.
     *
     * @return array<string, mixed>
     */
    public function normalize(Resource|SearchResponse $resource, ?SerializationOptions $options = null): array;

    /**
     * The Presentation API version produced, e.g. "3.0".
     */
    public function version(): string;
}
