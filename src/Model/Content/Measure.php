<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * @internal Range checks shared by content resources and canvases.
 */
final class Measure
{
    /**
     * @return positive-int
     */
    public static function positiveInt(string $resourceType, string $property, int $value): int
    {
        if ($value <= 0) {
            throw new InvalidArgumentException(sprintf('%s %s must be greater than 0, %d given', $resourceType, $property, $value));
        }

        return $value;
    }

    public static function positiveFloat(string $resourceType, string $property, float $value): float
    {
        if (!($value > 0) || is_infinite($value)) {
            throw new InvalidArgumentException(sprintf('%s %s must be greater than 0, %s given', $resourceType, $property, (string) $value));
        }

        return $value;
    }

    /**
     * Seconds for a media fragment, without trailing zeros: 302.05 → "302.05", 60.0 → "60".
     */
    public static function seconds(float $value): string
    {
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    public static function mediaType(string $resourceType, string $format): string
    {
        if (preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]*/[a-z0-9][a-z0-9!\#$&^_.+-]*(\s*;.*)?$#i', $format) !== 1) {
            throw new InvalidArgumentException(sprintf('%s format "%s" is not a media type (e.g. "image/jpeg")', $resourceType, $format));
        }

        return $format;
    }
}
