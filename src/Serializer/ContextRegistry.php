<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Serializer;

use Pcw\Iiif\Presentation\Model\Resource;

/**
 * Decides the top-level `@context`: the Presentation 3 context, preceded by the context
 * of every registered extension that the resource tree uses.
 *
 * The serialiser adds the contexts of the extensions the library models itself (navPlace,
 * GeoJSON for Feature bodies, and schema.org prefix for creativeWorkStatus) whenever it
 * writes them, so they don't need registering.
 *
 * @phpstan-type ContextEntry string|array<string, string>
 */
final class ContextRegistry
{
    public const PRESENTATION_3 = 'http://iiif.io/api/presentation/3/context.json';
    public const NAVPLACE = 'http://iiif.io/api/extension/navplace/context.json';
    public const GEOJSON = 'http://geojson.org/geojson-ld/geojson-context.jsonld';
    /** @var array<string, string> */
    public const SCHEMA = ['schema' => 'http://schema.org/'];

    /** @var array<string, callable(Resource): bool> */
    private array $extensions = [];

    public static function default(): self
    {
        return new self();
    }

    /**
     * @param callable(Resource): bool $isUsed whether the extension is used anywhere in the tree under the root
     */
    public function register(string $contextUri, callable $isUsed): self
    {
        $this->extensions[$contextUri] = $isUsed;

        return $this;
    }

    /**
     * @param list<ContextEntry> $used contexts known to be used, e.g. found while serialising; they come first
     *
     * @return string|non-empty-list<ContextEntry> a single URI, or a list with the Presentation context last
     */
    public function contextFor(Resource $root, array $used = []): string|array
    {
        /** @var list<ContextEntry> $contexts */
        $contexts = [];
        foreach ($used as $entry) {
            if (!in_array($entry, $contexts, true)) {
                $contexts[] = $entry;
            }
        }
        foreach ($this->extensions as $uri => $isUsed) {
            if (!in_array($uri, $contexts, true) && $isUsed($root)) {
                $contexts[] = $uri;
            }
        }
        if ($contexts === []) {
            return self::PRESENTATION_3;
        }
        $contexts[] = self::PRESENTATION_3;

        return $contexts;
    }
}
