<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\NavPlace;

final class GeoPoint
{
    /** @param array<string, mixed> $entity */
    public static function fromField(array $entity, string $field, ?LanguageMap $label = null): ?NavPlace
    {
        foreach (FieldReader::references($entity, $field) as $item) {
            $lat = $item['lat'] ?? null;
            $lon = $item['lon'] ?? null;
            $wkt = $item['value'] ?? $item['target_id'] ?? null;
            if ((!is_numeric($lat) || !is_numeric($lon)) && is_string($wkt)
                && preg_match('/^POINT\s*\(\s*(\S+)\s+(\S+)\s*\)$/iD', trim($wkt), $match) === 1) {
                [, $lon, $lat] = $match;
            }
            if (is_numeric($lat) && is_numeric($lon) && abs((float) $lat) <= 90 && abs((float) $lon) <= 180) {
                return NavPlace::point((float) $lat, (float) $lon, $label);
            }
        }

        return null;
    }
}
