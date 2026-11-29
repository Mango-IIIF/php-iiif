<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;

/**
 * IDs from URI templates. The placeholders are {base}, {item}, {key} and {name}; each template can
 * be overridden, e.g. ['manifest' => '{base}/objects/{item}/manifest.json'].
 */
final class TemplateIdStrategy implements PublishingIdStrategy
{
    public const DEFAULTS = [
        'manifest' => '{base}/manifest/{item}',
        'canvas' => '{base}/manifest/{item}/canvas/{key}',
        'annotation' => '{base}/manifest/{item}/annotation/{key}',
        'annotationPage' => '{base}/manifest/{item}/page/{name}',
        'collection' => '{base}/collection/{item}',
        'search' => '{base}/manifest/{item}/search',
        'autocomplete' => '{base}/manifest/{item}/autocomplete',
    ];

    /** @var array<string, string> */
    private readonly array $templates;

    /**
     * @param array<string, string> $templates overrides for DEFAULTS
     */
    public function __construct(private readonly string $base, array $templates = [])
    {
        $unknown = array_diff_key($templates, self::DEFAULTS);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown ID template "%s"; known: %s', array_key_first($unknown), implode(', ', array_keys(self::DEFAULTS))));
        }
        $this->templates = [...self::DEFAULTS, ...$templates];
    }

    public function manifest(string|int $item): string
    {
        return $this->build('manifest', ['item' => $item]);
    }

    public function canvas(string|int $item, string|int $key): string
    {
        return $this->build('canvas', ['item' => $item, 'key' => $key]);
    }

    public function annotation(string|int $item, string|int $key): string
    {
        return $this->build('annotation', ['item' => $item, 'key' => $key]);
    }

    public function annotationPage(string|int $item, string $name): string
    {
        return $this->build('annotationPage', ['item' => $item, 'name' => $name]);
    }

    public function parseManifest(string $uri): ?string
    {
        return $this->parse('manifest', $uri)['item'] ?? null;
    }

    public function collection(string|int $item): string
    {
        return $this->build('collection', ['item' => $item]);
    }

    public function search(string|int $item): string
    {
        return $this->build('search', ['item' => $item]);
    }

    public function autocomplete(string|int $item): string
    {
        return $this->build('autocomplete', ['item' => $item]);
    }

    public function parseCanvas(string $uri): ?array
    {
        return $this->parseItemAndKey('canvas', $uri);
    }

    public function parseAnnotation(string $uri): ?array
    {
        return $this->parseItemAndKey('annotation', $uri);
    }

    /**
     * @return array{item: string, key: string}|null
     */
    private function parseItemAndKey(string $template, string $uri): ?array
    {
        $parts = $this->parse($template, $uri);

        return isset($parts['item'], $parts['key']) ? ['item' => $parts['item'], 'key' => $parts['key']] : null;
    }

    /**
     * @param array<string, string|int> $values
     */
    private function build(string $template, array $values): string
    {
        $replace = ['{base}' => rtrim($this->base, '/')];
        foreach ($values as $name => $value) {
            $replace['{' . $name . '}'] = rawurlencode((string) $value);
        }

        return strtr($this->templates[$template], $replace);
    }

    /**
     * @return array<string, string>|null the placeholder values, or null if $uri doesn't fit the template
     */
    private function parse(string $template, string $uri): ?array
    {
        $pattern = preg_quote($this->templates[$template], '~');
        $pattern = str_replace(preg_quote('{base}', '~'), preg_quote(rtrim($this->base, '/'), '~'), $pattern);
        $pattern = (string) preg_replace('/\\\\\{(item|key|name)\\\\\}/', '(?P<$1>[^/?#]+)', $pattern);
        if (preg_match('~^' . $pattern . '$~', $uri, $m) !== 1) {
            return null;
        }

        return array_map(rawurldecode(...), array_filter($m, is_string(...), ARRAY_FILTER_USE_KEY));
    }
}
