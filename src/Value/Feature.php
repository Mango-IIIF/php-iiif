<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A GeoJSON Feature: a place with an optional label. Used in a NavPlace, or on its own as an
 * annotation body that geolocates part of a Canvas (IIIF Cookbook recipe 0139).
 *
 * Coordinates are written in GeoJSON order, [longitude, latitude].
 *
 * @phpstan-import-type LanguageInput from LanguageMap
 */
final class Feature implements Body
{
    private ?string $id = null;
    private ?LanguageMap $label = null;

    /**
     * @param array<array-key, mixed> $coordinates
     */
    private function __construct(private readonly string $geometryType, private readonly array $coordinates)
    {
    }

    /**
     * @param LanguageInput|null $label
     */
    public static function point(float $lat, float $lon, LanguageMap|string|array|null $label = null): self
    {
        return (new self('Point', self::position($lat, $lon)))->setLabel($label);
    }

    /**
     * An area bounded by one ring of positions.
     *
     * @param list<array{float, float}> $lonLat [longitude, latitude] pairs, in GeoJSON order
     * @param LanguageInput|null $label
     */
    public static function polygon(array $lonLat, LanguageMap|string|array|null $label = null): self
    {
        if (count($lonLat) < 3) {
            throw new InvalidArgumentException('A polygon needs at least three positions');
        }
        $ring = array_map(static fn (array $p): array => self::position($p[1], $p[0]), $lonLat);

        return (new self('Polygon', [$ring]))->setLabel($label);
    }

    /**
     * Any GeoJSON geometry, e.g. "LineString" or "MultiPolygon", with its coordinates as given.
     *
     * @param array<array-key, mixed> $coordinates
     * @param LanguageInput|null $label
     */
    public static function geometry(string $type, array $coordinates, LanguageMap|string|array|null $label = null): self
    {
        if (!in_array($type, ['Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon'], true)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a GeoJSON geometry type', $type));
        }

        return (new self($type, $coordinates))->setLabel($label);
    }

    public function getType(): string
    {
        return 'Feature';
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

    /**
     * Written as `properties.label`.
     *
     * @param LanguageInput|null $label
     */
    public function setLabel(LanguageMap|string|array|null $label): self
    {
        $this->label = $label === null ? null : LanguageMap::coerce($label);

        return $this;
    }

    public function getLabel(): ?LanguageMap
    {
        return $this->label;
    }

    public function getGeometryType(): string
    {
        return $this->geometryType;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getCoordinates(): array
    {
        return $this->coordinates;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $label = $this->label === null || $this->label->isEmpty() ? null : ['label' => $this->label->toArray()];

        return array_filter([
            'id' => $this->id,
            'type' => 'Feature',
            // GeoJSON requires `properties`; null when there are none.
            'properties' => $label,
            'geometry' => ['type' => $this->geometryType, 'coordinates' => $this->coordinates],
        ], static fn (string|array|null $v, string $k): bool => $v !== null || $k === 'properties', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @return array{float, float}
     */
    private static function position(float $lat, float $lon): array
    {
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            throw new InvalidArgumentException(sprintf('Latitude %s, longitude %s is not on Earth (latitude -90 to 90, longitude -180 to 180)', (string) $lat, (string) $lon));
        }

        return [$lon, $lat];
    }
}
