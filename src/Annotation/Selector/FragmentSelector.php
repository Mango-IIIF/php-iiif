<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\Measure;

/**
 * A W3C Media Fragment: a rectangle ("xywh=…") or a stretch of time ("t=…").
 */
final class FragmentSelector implements Selector
{
    use RefinableSelector;

    public const MEDIA_FRAGMENTS = 'http://www.w3.org/TR/media-frags/';

    private function __construct(private readonly string $value, private readonly ?string $conformsTo)
    {
    }

    /**
     * A rectangle in pixels.
     *
     * @param string|null $unit "pixel" writes the unit explicitly ("xywh=pixel:…"), which means the
     *        same as leaving it out; for percentages use xywhPercent()
     */
    public static function xywh(int $x, int $y, int $width, int $height, ?string $unit = null): self
    {
        if ($x < 0 || $y < 0) {
            throw new InvalidArgumentException(sprintf('Fragment x and y must be 0 or more, %d,%d given', $x, $y));
        }
        if ($unit !== null && $unit !== 'pixel') {
            throw new InvalidArgumentException(sprintf('Fragment unit must be "pixel" (use xywhPercent() for percentages), "%s" given', $unit));
        }

        return new self(sprintf('xywh=%s%d,%d,%d,%d', $unit === null ? '' : $unit . ':', $x, $y, Measure::positiveInt('Fragment', 'width', $width), Measure::positiveInt('Fragment', 'height', $height)), self::MEDIA_FRAGMENTS);
    }

    /**
     * A rectangle in percentages of the source's width and height.
     */
    public static function xywhPercent(float $x, float $y, float $width, float $height): self
    {
        return new self(sprintf(
            'xywh=percent:%s,%s,%s,%s',
            Measure::seconds($x),
            Measure::seconds($y),
            Measure::seconds(Measure::positiveFloat('Fragment', 'width', $width)),
            Measure::seconds(Measure::positiveFloat('Fragment', 'height', $height)),
        ), self::MEDIA_FRAGMENTS);
    }

    /**
     * From $start to $end seconds; without $end, to the end of the source.
     */
    public static function time(float $start, ?float $end = null): self
    {
        if ($start < 0 || !is_finite($start)) {
            throw new InvalidArgumentException(sprintf('Fragment start must be 0 or more, %s given', (string) $start));
        }
        if ($end !== null && (!($end > $start) || !is_finite($end))) {
            throw new InvalidArgumentException(sprintf('Fragment end must be after its start, %s given', (string) $end));
        }

        return new self('t=' . Measure::seconds($start) . ($end === null ? '' : ',' . Measure::seconds($end)), self::MEDIA_FRAGMENTS);
    }

    /**
     * Any fragment value, written unchanged.
     *
     * @param string|null $conformsTo null leaves `conformsTo` out
     */
    public static function fromValue(string $value, ?string $conformsTo = self::MEDIA_FRAGMENTS): self
    {
        if ($value === '') {
            throw new InvalidArgumentException('Fragment value must not be empty');
        }

        return new self(ltrim($value, '#'), $conformsTo);
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getConformsTo(): ?string
    {
        return $this->conformsTo;
    }

    /**
     * The time range of a "t=…" fragment, e.g. for sorting transcript segments; null if this
     * fragment has no time.
     *
     * @return array{start: float, end: float|null}|null
     */
    public function timeRange(): ?array
    {
        return self::parseTime($this->value);
    }

    /**
     * Reads the "t=" part of a media fragment, alone or among other parts ("xywh=…&t=…"), in seconds
     * or npt clock time: "t=54.04,60.04", "t=npt:0:01:30", "t=,20" (from 0), "t=95" (to the end).
     *
     * @return array{start: float, end: float|null}|null null if there is no valid "t=" part
     */
    public static function parseTime(string $fragment): ?array
    {
        foreach (explode('&', ltrim($fragment, '#')) as $part) {
            if (!str_starts_with($part, 't=')) {
                continue;
            }
            $range = substr($part, 2);
            if (str_starts_with($range, 'npt:')) {
                $range = substr($range, 4);
            }
            $times = explode(',', $range);
            if (count($times) > 2) {
                return null;
            }
            $start = $times[0] === '' ? 0.0 : self::seconds($times[0]);
            $end = isset($times[1]) ? self::seconds($times[1]) : null;
            if ($start === null || (isset($times[1]) && $end === null) || ($end !== null && $end <= $start)) {
                return null;
            }

            return ['start' => $start, 'end' => $end];
        }

        return null;
    }

    /**
     * "95", "95.5", "1:35" or "0:01:35.5" as seconds.
     */
    private static function seconds(string $time): ?float
    {
        if (preg_match('/^(?:(?:(\d+):)?(\d{1,2}):)?(\d+(?:\.\d+)?)$/', $time, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (float) $m[3];
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy(array_filter(
            ['type' => 'FragmentSelector', 'conformsTo' => $this->conformsTo, 'value' => $this->value],
            static fn (?string $v): bool => $v !== null,
        ));
    }

    public function toFragment(): ?string
    {
        return $this->refinedBy === null ? $this->value : null;
    }
}
