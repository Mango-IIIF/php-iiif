<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Exception;

/**
 * Thrown by `fromNullable()` constructors when required properties are null.
 *
 * Lists everything that is missing at once, e.g.
 * "Video https://stream.mux.com/abc.m3u8 is missing: height, duration".
 */
final class IncompleteResourceException extends InvalidArgumentException
{
    /**
     * @param non-empty-list<string> $missing
     */
    public function __construct(
        private readonly string $resourceType,
        private readonly string $resourceId,
        private readonly array $missing,
    ) {
        parent::__construct(sprintf('%s %s is missing: %s', $resourceType, $resourceId, implode(', ', $missing)));
    }

    public function resourceType(): string
    {
        return $this->resourceType;
    }

    public function resourceId(): string
    {
        return $this->resourceId;
    }

    /**
     * @return non-empty-list<string>
     */
    public function missing(): array
    {
        return $this->missing;
    }

    /**
     * Throws if any of the named values is null.
     *
     * @param array<string, mixed> $values property name => value
     */
    public static function assertComplete(string $resourceType, string $resourceId, array $values): void
    {
        $missing = array_keys(array_filter($values, static fn (mixed $v): bool => $v === null));
        if ($missing !== []) {
            throw new self($resourceType, $resourceId, $missing);
        }
    }
}
