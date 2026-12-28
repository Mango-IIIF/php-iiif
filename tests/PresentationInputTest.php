<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Input\PresentationInput;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Value\Behavior;
use PHPUnit\Framework\TestCase;

final class PresentationInputTest extends TestCase
{
    public function testValidCollectionFromJsonAndArray(): void
    {
        $input = new PresentationInput();
        $payload = [
            '@context' => 'http://iiif.io/api/presentation/3/context.json',
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['My Collection']],
            'summary' => ['en' => ['A short summary']],
            'rights' => 'https://creativecommons.org/licenses/by/4.0/',
            'behavior' => ['unordered'],
            'metadata' => [
                ['label' => ['en' => ['Creator']], 'value' => ['none' => ['Jane Doe']]],
            ],
            'requiredStatement' => [
                'label' => ['en' => ['Attribution']],
                'value' => ['en' => ['Example Archive']],
            ],
            'items' => [
                ['id' => 'https://example.org/manifest/1', 'type' => 'Manifest', 'label' => ['en' => ['Item 1']]],
                ['id' => 'https://example.org/collection/2', 'type' => 'Collection', 'label' => ['en' => ['Sub']]],
            ],
        ];

        $result = $input->collection($payload);
        self::assertTrue($result->isValid());
        self::assertSame([], $result->violations);
        self::assertInstanceOf(Collection::class, $result->resource);
        self::assertCount(2, $result->resource->getItems());
        self::assertSame([Behavior::Unordered], $result->resource->getBehaviors());

        $decoded = json_decode($result->toJson(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('https://example.org/collection/1', $decoded['id']);

        $fromJson = $input->collection(json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($fromJson->isValid());
        self::assertInstanceOf(Collection::class, $fromJson->resource);
    }

    public function testValidRangeAndStructuresWithThumbnailsAndTimeSegments(): void
    {
        $manifest = Manifest::create('https://example.org/manifest/1', ['en' => ['Audio']])
            ->addItem(Canvas::create('https://example.org/manifest/1/canvas/1')->setDuration(120.0));

        $input = new PresentationInput(maxRangeLevels: 2);
        $structures = [
            [
                'id' => 'https://example.org/manifest/1/range/1',
                'type' => 'Range',
                'label' => ['en' => ['Part 1']],
                'thumbnail' => [
                    [
                        'id' => 'https://example.org/thumb/1.jpg',
                        'type' => 'Image',
                        'format' => 'image/jpeg',
                        'width' => 200,
                        'height' => 150,
                        'label' => ['en' => ['Thumb']],
                    ],
                    [
                        'id' => 'https://example.org/thumb/2.jpg',
                        'type' => 'Image',
                    ],
                ],
                'items' => [
                    [
                        'id' => 'https://example.org/manifest/1/range/1-1',
                        'type' => 'Range',
                        'label' => ['en' => ['Section 1.1']],
                        'items' => [
                            ['id' => 'https://example.org/manifest/1/canvas/1#t=0,60.5', 'type' => 'Canvas'],
                        ],
                    ],
                ],
            ],
        ];

        $result = $input->structures($structures, $manifest);
        self::assertTrue($result->isValid());
        self::assertIsArray($result->resource);
        self::assertCount(1, $result->resource);
        self::assertInstanceOf(Range::class, $result->resource[0]);
        self::assertCount(2, $result->resource[0]->getThumbnails());

        $single = $input->range($structures[0], $manifest);
        self::assertTrue($single->isValid());
        self::assertInstanceOf(Range::class, $single->resource);
    }

    public function testMarkupAndControlCharactersProduceWarningAndPlainText(): void
    {
        $input = new PresentationInput();
        $result = $input->collection([
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['<b>Hello</b> &lt;script&gt;alert(1)&lt;/script&gt;']],
            'items' => [],
        ]);

        self::assertTrue($result->isValid());
        self::assertInstanceOf(Collection::class, $result->resource);
        self::assertSame('Hello alert(1)', $result->resource->getLabel()?->first('en'));
        self::assertNotEmpty($result->violations);
        self::assertSame('input-sanitized', $result->violations[0]->rule);
        self::assertFalse($result->violations[0]->isError());
    }

    public function testRejectsInvalidInputsAndBounds(): void
    {
        $input = new PresentationInput(maxBytes: 128, maxDepth: 8, maxRangeLevels: 1);

        // Byte limit
        $tooBig = $input->collection(str_repeat(' ', 200));
        self::assertFalse($tooBig->isValid());
        self::assertSame('input-size', $tooBig->violations[0]->rule);

        // Invalid JSON
        $badJson = $input->collection('{not valid json');
        self::assertFalse($badJson->isValid());
        self::assertSame('input-json', $badJson->violations[0]->rule);

        // Unsupported property
        $default = new PresentationInput();
        $unknownProp = $default->collection([
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['Test']],
            'evil' => true,
        ]);
        self::assertFalse($unknownProp->isValid());
        self::assertSame('input-property', $unknownProp->violations[0]->rule);

        // Invalid context
        $badContext = $default->collection([
            '@context' => 'https://evil.example/context.json',
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['Test']],
        ]);
        self::assertFalse($badContext->isValid());

        // Unsupported rights namespace
        $badRights = $default->collection([
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['Test']],
            'rights' => 'https://example.org/custom-licence',
        ]);
        self::assertFalse($badRights->isValid());

        // Unknown behavior
        $badBehavior = $default->collection([
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['Test']],
            'behavior' => ['not-a-behavior'],
        ]);
        self::assertFalse($badBehavior->isValid());

        // Exceeds maxRangeLevels
        $tooDeep = (new PresentationInput(maxRangeLevels: 1))->range([
            'id' => 'https://example.org/range/1',
            'type' => 'Range',
            'label' => ['en' => ['Top']],
            'items' => [
                [
                    'id' => 'https://example.org/range/2',
                    'type' => 'Range',
                    'label' => ['en' => ['Nested']],
                    'items' => [],
                ],
            ],
        ]);
        self::assertFalse($tooDeep->isValid());
        self::assertSame('input-range-levels', $tooDeep->violations[0]->rule);

        // Invalid time fragment in Range Canvas item
        $badSegment = $default->range([
            'id' => 'https://example.org/range/1',
            'type' => 'Range',
            'label' => ['en' => ['Top']],
            'items' => [
                ['id' => 'https://example.org/canvas/1#xywh=0,0,10,10', 'type' => 'Canvas'],
            ],
        ]);
        self::assertFalse($badSegment->isValid());

        // Non-HTTP URI rejected
        $badUri = $default->collection([
            'id' => 'javascript:alert(1)',
            'type' => 'Collection',
            'label' => ['en' => ['Bad']],
        ]);
        self::assertFalse($badUri->isValid());

        // Invalid result cannot serialize toJson()
        $this->expectException(\LogicException::class);
        $badUri->toJson();
    }

    public function testConstructorRejectsInvalidBounds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PresentationInput(maxBytes: 0);
    }

    public function testConstructorRejectsInvalidRangeLevels(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PresentationInput(maxRangeLevels: 0);
    }

    public function testRangeValidatesAgainstManifestCanvases(): void
    {
        $manifest = Manifest::create('https://example.org/manifest/1', ['en' => ['Book']])
            ->addItem(Canvas::forContent('https://example.org/canvas/1', Image::create('https://example.org/img/1.jpg', 'image/jpeg', 100, 100)));

        $result = (new PresentationInput())->range([
            'id' => 'https://example.org/range/1',
            'type' => 'Range',
            'label' => ['en' => ['Ch 1']],
            'items' => [
                ['id' => 'https://example.org/canvas/missing', 'type' => 'Canvas'],
            ],
        ], $manifest);

        self::assertFalse($result->isValid());
        self::assertNotEmpty($result->violations);
    }
}
