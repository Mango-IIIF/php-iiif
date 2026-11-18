<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Serializer;

use Pcw\Iiif\Presentation\Model\Resource;

/**
 * Decides the top-level `@context`: the Presentation 3 context, preceded by the context
 * of every registered extension that the resource tree uses.
 *
 * The serialiser adds the contexts of the extensions the library models itself (navPlace, and
 * GeoJSON for Feature bodies) whenever it writes them, so they don't need registering.
 */
final class ContextRegistry
{
    public const PRESENTATION_3 = 'http://iiif.io/api/presentation/3/context.json';
    public const NAVPLACE = 'http://iiif.io/api/extension/navplace/context.json';
    public const GEOJSON = 'http://geojson.org/geojson-ld/geojson-context.jsonld';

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
     * @param list<string> $used contexts known to be used, e.g. found while serialising; they come first
     *
     * @return string|non-empty-list<string> a single URI, or a list with the Presentation context last
     */
    public function contextFor(Resource $root, array $used = []): string|array
    {
        $contexts = array_values(array_unique($used));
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
