<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Value\NavDate;

final class IsoDate
{
    public static function toNavDate(?string $value): ?NavDate
    {
        $value = trim($value ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/D', $value) !== 1) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\DateMalformedStringException) {
            return null;
        }
        if (\DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        return NavDate::fromDateTime($date);
    }
}
