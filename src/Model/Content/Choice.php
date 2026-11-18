<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

use Pcw\Iiif\Presentation\Annotation\Body\Body;
use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;

/**
 * Alternatives for the same content, e.g. an HLS stream and an MP4, different resolutions, or
 * the same comment in several languages. Clients pick one.
 */
final class Choice implements Body
{
    /** @var list<ContentResource|TextualBody> */
    private array $items = [];

    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    public function getType(): string
    {
        return 'Choice';
    }

    public function addItem(ContentResource|TextualBody $item): self
    {
        $this->items[] = $item;

        return $this;
    }

    /**
     * @return list<ContentResource|TextualBody>
     */
    public function getItems(): array
    {
        return $this->items;
    }
}
