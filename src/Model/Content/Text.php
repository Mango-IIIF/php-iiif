<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

/**
 * A text resource such as a PDF, a web page or a WebVTT captions file.
 */
final class Text extends ContentResource
{
    public static function create(string $id, string $format): self
    {
        return new self($id, $format);
    }

    public function getType(): string
    {
        return 'Text';
    }
}
