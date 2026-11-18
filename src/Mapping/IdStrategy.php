<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

/**
 * Builds the URIs of the resources a site publishes from its own identifiers, and reads those
 * identifiers back out of a URI (e.g. the canvas an incoming annotation targets).
 */
interface IdStrategy
{
    public function manifest(string|int $item): string;

    public function canvas(string|int $item, string|int $key): string;

    public function annotation(string|int $item, string|int $key): string;

    public function annotationPage(string|int $item, string $name): string;

    /**
     * The item of a manifest URI this strategy built, or null if it isn't one.
     */
    public function parseManifest(string $uri): ?string;

    /**
     * The item and canvas key of a canvas URI this strategy built, or null if it isn't one.
     *
     * @return array{item: string, key: string}|null
     */
    public function parseCanvas(string $uri): ?array;

    /**
     * The item and key (e.g. the node ID) of an annotation URI this strategy built, or null if it
     * isn't one: what a site needs to find the entity when an annotation it published comes back to
     * be updated or deleted. A new annotation's draft ID (e.g. urn:uuid:…) gives null.
     *
     * @return array{item: string, key: string}|null
     */
    public function parseAnnotation(string $uri): ?array;
}
