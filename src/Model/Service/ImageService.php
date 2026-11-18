<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Service;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Content\Measure;

/**
 * Shared description of a IIIF Image API service (see ImageService3 and ImageService2).
 */
abstract class ImageService extends AbstractService
{
    private const LEVELS = ['level0', 'level1', 'level2'];

    private ?int $width = null;
    private ?int $height = null;
    /** @var list<array{width: int, height: int}> */
    private array $sizes = [];
    /** @var list<array{width: int, height: ?int, scaleFactors: list<int>}> */
    private array $tiles = [];
    private ?int $maxWidth = null;
    private ?int $maxHeight = null;
    private ?int $maxArea = null;
    /** @var list<string> */
    private array $extraFeatures = [];
    /** @var list<string> */
    private array $extraFormats = [];
    /** @var list<string> */
    private array $extraQualities = [];
    private ?string $protocol = null;

    final protected function __construct(string $id, private readonly string $profile)
    {
        parent::__construct(rtrim($id, '/'));
        if (!in_array($profile, self::LEVELS, true)) {
            throw new InvalidArgumentException(sprintf('Image service profile must be one of %s, "%s" given', implode(', ', self::LEVELS), $profile));
        }
    }

    /**
     * @param string $id the service base URI, without "/info.json"
     * @param string $profile compliance level: "level0", "level1" or "level2"
     */
    public static function create(string $id, string $profile = 'level0'): static
    {
        return new static($id, $profile);
    }

    /**
     * The compliance level, e.g. "level1".
     */
    public function getProfile(): string
    {
        return $this->profile;
    }

    public function setDimensions(int $width, int $height): static
    {
        $this->width = Measure::positiveInt('Image service', 'width', $width);
        $this->height = Measure::positiveInt('Image service', 'height', $height);

        return $this;
    }

    public function getWidth(): ?int
    {
        return $this->width;
    }

    public function getHeight(): ?int
    {
        return $this->height;
    }

    public function addSize(int $width, int $height): static
    {
        $this->sizes[] = [
            'width' => Measure::positiveInt('Image service size', 'width', $width),
            'height' => Measure::positiveInt('Image service size', 'height', $height),
        ];

        return $this;
    }

    /**
     * @return list<array{width: int, height: int}>
     */
    public function getSizes(): array
    {
        return $this->sizes;
    }

    /**
     * @param list<int> $scaleFactors
     */
    public function addTile(int $width, array $scaleFactors, ?int $height = null): static
    {
        $this->tiles[] = [
            'width' => Measure::positiveInt('Image service tile', 'width', $width),
            'height' => $height === null ? null : Measure::positiveInt('Image service tile', 'height', $height),
            'scaleFactors' => array_map(static fn (int $f): int => Measure::positiveInt('Image service tile', 'scale factor', $f), $scaleFactors),
        ];

        return $this;
    }

    /**
     * @return list<array{width: int, height: ?int, scaleFactors: list<int>}>
     */
    public function getTiles(): array
    {
        return $this->tiles;
    }

    public function setMaxWidth(?int $maxWidth): static
    {
        $this->maxWidth = $maxWidth === null ? null : Measure::positiveInt('Image service', 'maxWidth', $maxWidth);

        return $this;
    }

    public function getMaxWidth(): ?int
    {
        return $this->maxWidth;
    }

    public function setMaxHeight(?int $maxHeight): static
    {
        $this->maxHeight = $maxHeight === null ? null : Measure::positiveInt('Image service', 'maxHeight', $maxHeight);

        return $this;
    }

    public function getMaxHeight(): ?int
    {
        return $this->maxHeight;
    }

    public function setMaxArea(?int $maxArea): static
    {
        $this->maxArea = $maxArea === null ? null : Measure::positiveInt('Image service', 'maxArea', $maxArea);

        return $this;
    }

    public function getMaxArea(): ?int
    {
        return $this->maxArea;
    }

    public function addExtraFeature(string $feature): static
    {
        if (!in_array($feature, $this->extraFeatures, true)) {
            $this->extraFeatures[] = $feature;
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExtraFeatures(): array
    {
        return $this->extraFeatures;
    }

    /**
     * A format beyond the compliance level, e.g. "png".
     */
    public function addExtraFormat(string $format): static
    {
        if (!in_array($format, $this->extraFormats, true)) {
            $this->extraFormats[] = $format;
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExtraFormats(): array
    {
        return $this->extraFormats;
    }

    /**
     * A quality beyond the compliance level, e.g. "gray".
     */
    public function addExtraQuality(string $quality): static
    {
        if (!in_array($quality, $this->extraQualities, true)) {
            $this->extraQualities[] = $quality;
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExtraQualities(): array
    {
        return $this->extraQualities;
    }

    /**
     * The Image API protocol URI, "http://iiif.io/api/image", as written in info.json. Null leaves it out.
     */
    public function setProtocol(?string $protocol): static
    {
        $this->protocol = $protocol;

        return $this;
    }

    public function getProtocol(): ?string
    {
        return $this->protocol;
    }
}
