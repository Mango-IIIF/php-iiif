<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

/**
 * Rebuilds descriptive HTML using the IIIF Presentation 3 allowlist.
 */
final class HtmlSanitizer
{
    private const TAGS = ['a', 'b', 'br', 'i', 'img', 'p', 'small', 'span', 'sub', 'sup'];
    private const DROP = ['script', 'style', 'template', 'iframe', 'object', 'svg', 'math'];

    public function sanitize(string $html): string
    {
        $clean = trim($this->children($this->body($html), true));

        return $clean === '' || $this->isHtml($clean) ? $clean : '<span>' . $clean . '</span>';
    }

    public function toPlainText(string $html): string
    {
        return trim(str_replace(['<', '>'], '', $this->children($this->body($html), false)));
    }

    public function isHtml(string $value): bool
    {
        $value = trim($value);

        return str_starts_with($value, '<') && str_ends_with($value, '>');
    }

    /**
     * Whether $value contains any tag or comment, anywhere (not only at its ends, as isHtml() checks).
     */
    public function hasMarkup(string $value): bool
    {
        return preg_match('~<(?:/?[a-z][a-z0-9-]*(?:[\s/>]|$)|!--)~i', $value) === 1;
    }

    /**
     * HTML stays HTML, sanitised (and wrapped in <span> if it doesn't start and end with a tag);
     * plain text stays plain text. For values that may be either, such as a credit line.
     */
    public function sanitizeIfMarkup(string $value): string
    {
        return $this->hasMarkup($value) ? $this->sanitize($value) : $this->toPlainText($value);
    }

    private function body(string $html): ?\DOMElement
    {
        $dom = new \DOMDocument();
        $dom->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );

        return $dom->getElementsByTagName('body')->item(0);
    }

    private function children(?\DOMNode $parent, bool $html): string
    {
        $output = '';
        foreach ($parent->childNodes ?? [] as $node) {
            if ($node instanceof \DOMText) {
                $output .= $html ? self::escape($node->data) : $node->data;
                continue;
            }
            if (!$node instanceof \DOMElement || in_array($node->tagName, self::DROP, true)) {
                continue;
            }
            $tag = $node->tagName;
            $content = $this->children($node, $html);
            if (!$html) {
                $output .= $content;
                if (in_array($tag, ['br', 'p', 'div', 'li'], true)) {
                    $output .= ' ';
                }
            } elseif (!in_array($tag, self::TAGS, true)) {
                $output .= $content;
            } elseif ($tag === 'br') {
                $output .= '<br />';
            } elseif ($tag === 'img') {
                $src = self::url($node, 'src', '~^https?://~i');
                if ($src !== null) {
                    $output .= '<img src="' . self::escape($src) . '" alt="' . self::escape($node->getAttribute('alt')) . '" />';
                }
            } else {
                $href = $tag === 'a' ? self::url($node, 'href', '~^(https?://|mailto:)~i') : null;
                $attributes = $href === null ? '' : ' href="' . self::escape($href) . '"';
                $output .= "<$tag$attributes>$content</$tag>";
            }
        }

        return $output;
    }

    private static function url(\DOMElement $node, string $attribute, string $prefix): ?string
    {
        $url = trim($node->getAttribute($attribute));

        return preg_match($prefix, $url) === 1 && preg_match('/[\x00-\x20\x7F]/', $url) !== 1 ? $url : null;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
