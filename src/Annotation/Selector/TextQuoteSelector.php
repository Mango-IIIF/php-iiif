<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Annotation\Selector;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * A quoted stretch of text, with a little of the text before and after it: how a search response
 * says where a match falls in an annotation's text (IIIF Content Search API 2.0).
 */
final class TextQuoteSelector implements Selector
{
    private function __construct(
        private readonly string $exact,
        private readonly ?string $prefix,
        private readonly ?string $suffix,
    ) {
    }

    public static function create(string $exact, ?string $prefix = null, ?string $suffix = null): self
    {
        if ($exact === '') {
            throw new InvalidArgumentException('A TextQuoteSelector needs the exact text');
        }

        return new self($exact, $prefix === '' ? null : $prefix, $suffix === '' ? null : $suffix);
    }

    /**
     * The first match of $query in $text, with up to $context characters either side trimmed to
     * word boundaries, or null if there is none. Characters, not bytes, so Welsh and other
     * non-ASCII text is never cut mid-letter. The exact text is as it appears in $text, whatever
     * the case of the query.
     */
    public static function fromMatch(string $text, string $query, int $context = 30, bool $caseSensitive = false): ?self
    {
        if ($query === '' || $context < 0) {
            return null;
        }
        $at = $caseSensitive ? mb_strpos($text, $query, 0, 'UTF-8') : mb_stripos($text, $query, 0, 'UTF-8');
        if ($at === false) {
            return null;
        }
        $length = mb_strlen($query, 'UTF-8');
        $textLength = mb_strlen($text, 'UTF-8');
        $start = max(0, $at - $context);
        $prefix = self::trimPrefix($text, $start, mb_substr($text, $start, $at - $start, 'UTF-8'));
        $suffixRaw = mb_substr($text, $at + $length, $context, 'UTF-8');
        $suffix = self::trimSuffix($text, $at + $length + mb_strlen($suffixRaw, 'UTF-8'), $textLength, $suffixRaw);

        return self::create(
            mb_substr($text, $at, $length, 'UTF-8'),
            $prefix,
            $suffix,
        );
    }

    private static function trimPrefix(string $text, int $start, string $prefix): string
    {
        if ($start === 0 || $prefix === '') {
            return $prefix;
        }
        $before = mb_substr($text, max(0, $start - 2), min(2, $start), 'UTF-8');
        if (preg_match('/(?:[\p{L}\p{N}\p{M}]|[\p{L}\p{N}][\'’\-])$/u', $before) === 1
            && preg_match('/^\s/u', $prefix) !== 1) {
            return preg_replace('/^\S+\s+/u', '', $prefix) ?? $prefix;
        }

        return preg_replace('/^\s+/u', '', $prefix) ?? $prefix;
    }

    private static function trimSuffix(string $text, int $end, int $textLength, string $suffix): string
    {
        if ($end >= $textLength || $suffix === '') {
            return $suffix;
        }
        $after = mb_substr($text, $end, 2, 'UTF-8');
        if (preg_match('/^(?:[\p{L}\p{N}\p{M}]|[\'’\-][\p{L}\p{N}])/u', $after) === 1
            && preg_match('/\s$/u', $suffix) !== 1) {
            return preg_replace('/\s+\S+$/u', '', $suffix) ?? $suffix;
        }

        return preg_replace('/\s+$/u', '', $suffix) ?? $suffix;
    }

    public function getExact(): string
    {
        return $this->exact;
    }

    public function getPrefix(): ?string
    {
        return $this->prefix;
    }

    public function getSuffix(): ?string
    {
        return $this->suffix;
    }

    public function toArray(): array
    {
        return array_filter(
            ['type' => 'TextQuoteSelector', 'prefix' => $this->prefix, 'exact' => $this->exact, 'suffix' => $this->suffix],
            static fn (?string $v): bool => $v !== null,
        );
    }

    public function toFragment(): ?string
    {
        return null;
    }
}
