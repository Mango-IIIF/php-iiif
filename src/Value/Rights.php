<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Value;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A `rights` URI. IIIF v3 only allows Creative Commons licences, RightsStatements.org
 * statements, or URIs from a namespace registered through the extension mechanism.
 *
 * Licences outside these (e.g. a house licence) belong in `requiredStatement` instead.
 */
final class Rights implements \Stringable
{
    private const DEFAULT_NAMESPACES = [
        'http://creativecommons.org/licenses/',
        'http://creativecommons.org/publicdomain/',
        'http://rightsstatements.org/vocab/',
    ];

    /** @var list<string> */
    private static array $extraNamespaces = [];

    private function __construct(private readonly string $uri)
    {
    }

    public static function uri(string $uri): self
    {
        if (!self::isAllowed($uri)) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not a Creative Commons or RightsStatements.org URI (or a registered extension namespace); '
                . 'put other licences in requiredStatement instead',
                $uri,
            ));
        }

        return new self($uri);
    }

    public static function isAllowed(string $uri): bool
    {
        $uri = self::normaliseScheme($uri);
        foreach ([...self::DEFAULT_NAMESPACES, ...self::$extraNamespaces] as $namespace) {
            if (str_starts_with($uri, $namespace) && strlen($uri) > strlen($namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Allows URIs under a namespace registered through the IIIF extension mechanism.
     */
    public static function allowNamespace(string $prefix): void
    {
        $prefix = self::normaliseScheme($prefix);
        if (!in_array($prefix, self::$extraNamespaces, true)) {
            self::$extraNamespaces[] = $prefix;
        }
    }

    /**
     * @internal Restores the default namespaces (for tests).
     */
    public static function resetNamespaces(): void
    {
        self::$extraNamespaces = [];
    }

    public function __toString(): string
    {
        return $this->uri;
    }

    private static function normaliseScheme(string $uri): string
    {
        return (string) preg_replace('#^https://#i', 'http://', $uri);
    }
}
