<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

/**
 * A `navPlace` (IIIF navPlace extension): the places a resource is about, as a GeoJSON
 * FeatureCollection, so viewers can show it on a map (IIIF Cookbook recipes 0154, 0240 and 0318).
 * Using one adds the navPlace context to the document.
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class NavPlace
{
    /** @var list<Feature> */
    private array $features = [];

    private function __construct(private ?string $id)
    {
    }

    public static function create(?string $id = null): self
    {
        return new self($id);
    }

    /**
     * A single point.
     *
     * @param LanguageInput|null $label
     */
    public static function point(float $lat, float $lon, LanguageMap|string|array|null $label = null): self
    {
        return self::create()->addFeature(Feature::point($lat, $lon, $label));
    }

    /**
     * A single area.
     *
     * @param list<array{float, float}> $lonLat [longitude, latitude] pairs, in GeoJSON order
     * @param LanguageInput|null $label
     */
    public static function polygon(array $lonLat, LanguageMap|string|array|null $label = null): self
    {
        return self::create()->addFeature(Feature::polygon($lonLat, $label));
    }

    public function setId(?string $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function addFeature(Feature $feature): self
    {
        $this->features[] = $feature;

        return $this;
    }

    /**
     * @return list<Feature>
     */
    public function getFeatures(): array
    {
        return $this->features;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'type' => 'FeatureCollection',
            'features' => array_map(static fn (Feature $f): array => $f->toArray(), $this->features),
        ], static fn (string|array|null $v): bool => $v !== null);
    }
}
