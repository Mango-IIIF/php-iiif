<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Parser\PresentationParser;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Validation\Validator;
use Pcw\Iiif\Presentation\Validation\Violation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CookbookConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function cookbookFixtures(): iterable
    {
        $files = glob(__DIR__ . '/Fixtures/cookbook/*.json');
        self::assertNotFalse($files);
        sort($files);

        foreach ($files as $file) {
            yield basename($file, '.json') => [$file];
        }
    }

    #[DataProvider('cookbookFixtures')]
    public function testCookbookFixtureParsesValidatesAndRoundTrips(string $fixturePath): void
    {
        $json = file_get_contents($fixturePath);
        self::assertIsString($json);

        /** @var array<string, mixed> $original */
        $original = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $parser = new PresentationParser();
        $resource = $parser->parse($json);

        $expectedType = $original['type'] ?? null;
        if ($expectedType === 'Collection') {
            self::assertInstanceOf(Collection::class, $resource);
        } else {
            self::assertInstanceOf(Manifest::class, $resource);
        }

        // 1. Validate parsed model with zero errors
        $validator = new Validator();
        $errors = array_values(array_filter(
            $validator->validate($resource),
            static fn (Violation $v): bool => $v->isError(),
        ));
        self::assertSame(
            [],
            array_map(static fn (Violation $v): string => "{$v->path}: [{$v->rule}] {$v->message}", $errors),
            'Unexpected validation errors for ' . basename($fixturePath),
        );

        // 2. Serialize back to Presentation 3.0 JSON-LD and check core semantic preservation
        $serializer = new Serializer();
        $serialized = $serializer->normalize($resource);

        self::assertSame($original['id'], $serialized['id']);
        self::assertSame($original['type'], $serialized['type']);

        if (isset($original['label'])) {
            self::assertSame($original['label'], $serialized['label'] ?? null);
        }
        if (isset($original['items']) && is_array($original['items'])) {
            self::assertIsArray($serialized['items'] ?? null);
            self::assertCount(count($original['items']), $serialized['items']);
        }
        if (isset($original['structures']) && is_array($original['structures'])) {
            self::assertIsArray($serialized['structures'] ?? null);
            self::assertCount(count($original['structures']), $serialized['structures']);
        }
        foreach (['viewingDirection', 'behavior', 'rights', 'navDate'] as $key) {
            if (isset($original[$key])) {
                self::assertSame($original[$key], $serialized[$key] ?? null, "Mismatch on property {$key}");
            }
        }
        foreach (['navPlace', 'provider', 'homepage', 'rendering', 'seeAlso', 'start', 'thumbnail'] as $key) {
            if (isset($original[$key])) {
                self::assertArrayHasKey($key, $serialized, "Missing property {$key}");
            }
        }

        // 3. Idempotent round-trip: re-parsing serialized JSON yields identical normalized output
        $reparsed = $parser->parse($serializer->serialize($resource));
        self::assertSame($serialized, $serializer->normalize($reparsed));
    }
}
