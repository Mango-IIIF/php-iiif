<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A `navDate`: an xsd:dateTime in UTC, always written with a "Z" suffix,
 * e.g. "1956-10-04T00:00:00Z".
 */
final class NavDate implements \Stringable
{
    private const XSD_DATETIME = '/^\d{4,}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    private function __construct(private readonly \DateTimeImmutable $value)
    {
    }

    public static function fromDate(int $year, int $month = 1, int $day = 1): self
    {
        if (!checkdate($month, $day, $year)) {
            throw new InvalidArgumentException(sprintf('%04d-%02d-%02d is not a valid date', $year, $month, $day));
        }

        return new self(new \DateTimeImmutable(
            sprintf('%04d-%02d-%02dT00:00:00', $year, $month, $day),
            new \DateTimeZone('UTC'),
        ));
    }

    public static function fromDateTime(\DateTimeInterface $dateTime): self
    {
        return new self(\DateTimeImmutable::createFromInterface($dateTime)->setTimezone(new \DateTimeZone('UTC')));
    }

    /**
     * @param string $value an xsd:dateTime with a timezone, e.g. "1956-10-04T00:00:00Z" or "1956-10-04T10:00:00+01:00"
     */
    public static function fromString(string $value): self
    {
        if (preg_match(self::XSD_DATETIME, $value) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not an xsd:dateTime with a timezone (e.g. "1956-10-04T00:00:00Z"); use NavDate::fromDate() for plain dates',
                $value,
            ));
        }
        try {
            $dateTime = new \DateTimeImmutable($value);
        } catch (\Exception $e) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid date-time', $value), 0, $e);
        }

        return self::fromDateTime($dateTime);
    }

    public function toDateTime(): \DateTimeImmutable
    {
        return $this->value;
    }

    public function __toString(): string
    {
        // Format the year separately so years before 1000 keep four digits.
        return sprintf('%04d-%s', (int) $this->value->format('Y'), $this->value->format('m-d\TH:i:s\Z'));
    }
}
