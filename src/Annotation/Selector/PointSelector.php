<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A point in space (x, y), in time (t), or both: e.g. a pin on an image (IIIF Cookbook recipe 0135)
 * or the moment playback starts (recipe 0015).
 */
final class PointSelector implements Selector
{
    use RefinableSelector;

    private function __construct(private readonly ?int $x, private readonly ?int $y, private readonly ?float $t)
    {
    }

    public static function xy(int $x, int $y): self
    {
        return self::create($x, $y);
    }

    public static function t(float $seconds): self
    {
        return self::create(t: $seconds);
    }

    /**
     * x and y must be given together; at least one of them or t is needed.
     */
    public static function create(?int $x = null, ?int $y = null, ?float $t = null): self
    {
        if (($x === null) !== ($y === null)) {
            throw new InvalidArgumentException('PointSelector x and y must be given together');
        }
        if ($x === null && $t === null) {
            throw new InvalidArgumentException('PointSelector needs x and y, t, or both');
        }
        if (($x !== null && $x < 0) || ($y !== null && $y < 0) || ($t !== null && ($t < 0 || !is_finite($t)))) {
            throw new InvalidArgumentException('PointSelector x, y and t must be 0 or more');
        }

        return new self($x, $y, $t);
    }

    public function getX(): ?int
    {
        return $this->x;
    }

    public function getY(): ?int
    {
        return $this->y;
    }

    public function getT(): ?float
    {
        return $this->t;
    }

    public function toArray(): array
    {
        return $this->appendRefinedBy(array_filter(
            ['type' => 'PointSelector', 'x' => $this->x, 'y' => $this->y, 't' => $this->t],
            static fn (string|int|float|null $v): bool => $v !== null,
        ));
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
