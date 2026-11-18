<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Model\Content;

final class Dataset extends ContentResource
{
    public static function create(string $id, string $format): self
    {
        return new self($id, $format);
    }

    public function getType(): string
    {
        return 'Dataset';
    }
}
