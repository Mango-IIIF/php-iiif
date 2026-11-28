<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Input\PresentationInput;
use Pcw\Iiif\Presentation\Mapping\AnnotationMapper;
use Pcw\Iiif\Presentation\Mapping\AnnotationMappingConfig;
use Pcw\Iiif\Presentation\Mapping\AnnotationParser;
use Pcw\Iiif\Presentation\Mapping\TemplateIdStrategy;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use PHPUnit\Framework\TestCase;

final class EditorCompatibilityTest extends TestCase
{
    private const EXTERNAL_MANIFEST = 'https://external.example/iiif/manifest';
    private const EXTERNAL_CANVAS = 'https://external.example/iiif/canvas/1';
    private const GENERATOR = ['type' => 'Software', 'name' => 'RAMP prototype'];

    public function testNestedRangeThumbnailsAreValidatedAndPreserved(): void
    {
        $thumbnail = ['id' => 'https://example.org/poster.jpg?time=0', 'type' => 'Image', 'format' => 'image/jpeg'];
        $sized = ['id' => 'https://example.org/cover.jpg', 'type' => 'Image', 'width' => 160, 'height' => 120];
        $range = [
            'id' => 'https://example.org/ranges/1',
            'type' => 'Range',
            'label' => ['en' => ['Contents']],
            'items' => [[
                'id' => 'https://example.org/ranges/2',
                'type' => 'Range',
                'label' => ['en' => ['Part one']],
                'thumbnail' => [$thumbnail, $sized],
                'items' => [['id' => self::EXTERNAL_CANVAS . '#t=0,12', 'type' => 'Canvas']],
            ]],
        ];
        $input = new PresentationInput();
        $result = $input->structures([$range]);
        self::assertTrue($result->isValid());
        self::assertEquals([$thumbnail, $sized], $result->data[0]['items'][0]['thumbnail']);

        $manifest = Manifest::create(self::EXTERNAL_MANIFEST)->addItem(Canvas::create(self::EXTERNAL_CANVAS, duration: 20));
        self::assertTrue($input->structures([$range], $manifest)->isValid());
        $range['items'][0]['items'][0]['id'] = self::EXTERNAL_CANVAS . '/missing#t=0,12';
        $missing = $input->structures([$range], $manifest);
        self::assertFalse($missing->isValid());
        self::assertSame('range-canvas', $missing->violations[0]->rule);
        self::assertSame('structures[0].items[0].items[0].id', $missing->violations[0]->path);
        self::assertTrue($input->structures([$range])->isValid());

        $range['items'][0]['thumbnail'][0]['id'] = 'javascript:alert(1)';
        $result = $input->structures([$range]);
        self::assertFalse($result->isValid());
        self::assertSame('structures[0].items[0].thumbnail[0].id', $result->violations[0]->path);

        $manifest->setLabel('An item')
            ->addStructure(Range::create('https://example.org/ranges/missing', 'Contents')->addCanvas(self::EXTERNAL_CANVAS . '/missing'));
        $this->expectException(InvalidResourceException::class);
        $this->expectExceptionMessage('is not a Canvas in this Manifest');
        (new Serializer())->normalize($manifest, new SerializationOptions(strict: true));
    }

    public function testRampFieldsAndNamedCreatorRoundTrip(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $config = self::config()
            ->annotationGenerator('annotation_generator')
            ->classification('classification')
            ->bodyPurpose('body_purpose')
            ->resources('resource.uri', title: false)
            ->resourceFormat('resource.format')
            ->resourceLabel(['en' => 'resource.name']);
        $parser = new AnnotationParser($ids, $config);
        $mapper = new AnnotationMapper($ids, $config);
        $source = 'https://www.wikidata.org/wiki/Q222595';
        $note = [
            'type' => 'Annotation',
            'motivation' => 'linking',
            'creator' => ['type' => 'Person', 'name' => 'Submitted name'],
            'generator' => self::GENERATOR,
            'target' => self::EXTERNAL_CANVAS . '#t=54.04,115.34',
            'body' => [
                ['type' => 'TextualBody', 'purpose' => 'tagging', 'language' => 'en', 'value' => 'British Army'],
                ['type' => 'TextualBody', 'purpose' => 'classifying', 'value' => 'Concept', 'format' => 'text/plain'],
                ['type' => 'Text', 'id' => $source, 'format' => 'text/html', 'label' => ['en' => ['British Army']]],
            ],
        ];
        $fields = $parser->parse($note, item: 42, manifest: [self::EXTERNAL_CANVAS]);
        self::assertSame([['value' => 'Concept']], $fields['classification']);
        self::assertSame([['value' => self::GENERATOR['name']]], $fields['annotation_generator']);
        self::assertArrayNotHasKey('author_name', $fields);

        $creator = ['id' => 'https://example.org/users/1', 'type' => 'Person', 'name' => 'Rhys Evans'];
        $entity = $fields + ['nid' => 1, 'author_uri' => $creator['id'], 'author_name' => $creator['name']];
        $published = (new Serializer())->normalize($mapper->map($entity), new SerializationOptions(strict: true));
        self::assertSame($creator, $published['creator']);
        self::assertSame(self::GENERATOR, $published['generator']);
        self::assertSame('tagging', $published['body'][0]['purpose']);
        self::assertSame('en', $published['body'][0]['language']);
        self::assertSame('classifying', $published['body'][1]['purpose']);
        self::assertArrayNotHasKey('language', $published['body'][1]);
        self::assertSame(['id' => $source, 'type' => 'Text', 'format' => 'text/html'], $published['body'][2]['source']);
        self::assertSame($fields, $parser->parse($published, item: 42, manifest: [self::EXTERNAL_CANVAS]));
    }

    public function testExternalAndLocalWholeManifestTargetsRoundTrip(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $config = self::config();
        $parser = new AnnotationParser($ids, $config);
        $mapper = new AnnotationMapper($ids, $config);
        $serializer = new Serializer();
        $manifest = Manifest::create(self::EXTERNAL_MANIFEST);
        $target = ['id' => self::EXTERNAL_MANIFEST, 'type' => 'Manifest'];
        $note = self::note($target);
        $fields = $parser->parse($note, item: 42);
        self::assertSame($fields, $parser->parse(self::note(self::EXTERNAL_MANIFEST), item: 42, manifest: $manifest));
        self::assertSame([['value' => self::EXTERNAL_MANIFEST]], $fields['target_manifest']);
        self::assertSame([], $fields['target_uri']);
        self::assertSame($target, $serializer->normalize($mapper->map($fields + ['nid' => 1]))['target']);
        self::assertArrayHasKey(self::EXTERNAL_MANIFEST, $mapper->mapPages([$fields + ['nid' => 1]]));

        $local = self::note($ids->manifest(42));
        $fields = $parser->parse($local);
        self::assertSame([], $fields['target_manifest']);
        self::assertSame(['id' => $ids->manifest(42), 'type' => 'Manifest'], $serializer->normalize($mapper->map($fields + ['nid' => 1]))['target']);
    }

    public function testManifestMembershipAndTemporalPoint(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $config = self::config();
        $parser = new AnnotationParser($ids, $config);
        $canvas = $ids->canvas(42, 1);
        $manifest = Manifest::create($ids->manifest(42))->addItem(Canvas::create($canvas, duration: 150));
        $mapper = new AnnotationMapper($ids, $config);
        $serializer = new Serializer();
        foreach ([['x' => 0, 'y' => 4], ['t' => 14.5], ['x' => 0, 'y' => 4, 't' => 14.5]] as $coordinates) {
            $point = ['type' => 'PointSelector'] + $coordinates;
            $note = self::note(['type' => 'SpecificResource', 'source' => $canvas, 'selector' => $point]);
            $note['body'] = ['type' => 'TextualBody', 'value' => 'Text without a language'];
            $fields = $parser->parse($note, manifest: $manifest);
            $published = $serializer->normalize($mapper->map($fields + ['nid' => 1]));
            self::assertSame($point, $published['target']['selector']);
            self::assertSame($note['body']['value'], $published['body']['value']);
            self::assertArrayNotHasKey('language', $published['body']);
        }

        foreach ([$manifest, [$canvas]] as $context) {
            $this->assertInvalidTarget($parser, self::note($ids->canvas(42, 2) . '#t=3'), $context);
            $this->assertInvalidTarget($parser, self::note(self::EXTERNAL_CANVAS), $context);
        }
    }

    /**
     * @param array<string, mixed> $note
     * @param Manifest|list<string> $context
     */
    private function assertInvalidTarget(AnnotationParser $parser, array $note, Manifest|array $context): void
    {
        try {
            $parser->parse($note, item: 42, manifest: $context);
            self::fail('Expected an unknown canvas to be rejected');
        } catch (InvalidResourceException $e) {
            self::assertSame('parse-target-canvas', $e->violations()[0]->rule);
        }
    }

    /**
     * @param array<string, mixed>|string $target
     *
     * @return array<string, mixed>
     */
    private static function note(array|string $target): array
    {
        return ['type' => 'Annotation', 'motivation' => 'commenting', 'target' => $target];
    }

    private static function config(): AnnotationMappingConfig
    {
        return AnnotationMappingConfig::create()
            ->item('item')
            ->motivation('motivation')
            ->targetCanvas('target_canvas')
            ->targetUri('target_uri')
            ->targetManifest('target_manifest')
            ->selector('selector')
            ->creator('author_uri', 'author_name')
            ->body(['en' => 'text_en', 'none' => 'text']);
    }
}
