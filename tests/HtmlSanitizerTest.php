<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Mapping\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    public function testSanitizePreservesAllowedIiifHtmlSubset(): void
    {
        $sanitizer = new HtmlSanitizer();
        $html = '<p><b>Bold</b> <i>Italic</i> <small>Small</small> H<sub>2</sub>O x<sup>2</sup><br><a href="https://example.org/page" onclick="alert(1)">Link</a> <a href="mailto:info@example.org">Email</a> <img src="https://example.org/a.png" alt="Logo" onerror="alert(1)"></p>';

        $clean = $sanitizer->sanitize($html);
        self::assertSame(
            '<p><b>Bold</b> <i>Italic</i> <small>Small</small> H<sub>2</sub>O x<sup>2</sup><br /><a href="https://example.org/page">Link</a> <a href="mailto:info@example.org">Email</a> <img src="https://example.org/a.png" alt="Logo" /></p>',
            $clean,
        );
    }

    public function testSanitizeDropsDangerousElementsAndUnsafeUrls(): void
    {
        $sanitizer = new HtmlSanitizer();

        $xss = '<p>Safe<script>alert("xss")</script><style>body{display:none}</style><iframe src="https://evil.test"></iframe><svg><onload></svg><math>x</math></p>';
        self::assertSame('<p>Safe</p>', $sanitizer->sanitize($xss));

        // Disallowed protocols stripped from href/src
        $badLinks = '<p><a href="javascript:alert(1)">Click</a><img src="data:image/svg+xml,<svg/>" alt="bad" /><img src="https://example.org/bad url" alt="space" /></p>';
        self::assertSame('<p><a>Click</a></p>', $sanitizer->sanitize($badLinks));
    }

    public function testSanitizeWrapsPlainOrUnwrappedContentInSpanAndUnwrapsUnknownTags(): void
    {
        $sanitizer = new HtmlSanitizer();

        self::assertSame('', $sanitizer->sanitize('   '));
        self::assertSame('<span>Hello &amp; welcome</span>', $sanitizer->sanitize('Hello & welcome'));
        self::assertSame('<span>Section <b>one</b></span>', $sanitizer->sanitize('<div>Section <b>one</b></div>'));
    }

    public function testPlainTextHasMarkupIsHtmlAndSanitizeIfMarkup(): void
    {
        $sanitizer = new HtmlSanitizer();

        self::assertTrue($sanitizer->isHtml('<p>Hello</p>'));
        self::assertFalse($sanitizer->isHtml('Hello <b>world</b>'));

        self::assertTrue($sanitizer->hasMarkup('Hello <b>world</b>'));
        self::assertTrue($sanitizer->hasMarkup('Note <!-- comment -->'));
        self::assertFalse($sanitizer->hasMarkup('2 < 3 and 5 > 4'));

        self::assertSame('Line 1 Line 2', $sanitizer->toPlainText('<p>Line 1</p><p>Line 2<script>bad()</script></p>'));
        self::assertSame('2  3 & 5  4', $sanitizer->toPlainText('2 &lt; 3 &amp; 5 &gt; 4'));

        self::assertSame('Credit: Archive', $sanitizer->sanitizeIfMarkup('Credit: Archive'));
        self::assertSame('<span>Credit: <a href="https://example.org">Archive</a></span>', $sanitizer->sanitizeIfMarkup('Credit: <a href="https://example.org">Archive</a>'));
    }
}
