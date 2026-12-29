<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\CssSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\ImageApiSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\RangeSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\SvgSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextPositionSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Input\PresentationInput;
use Pcw\Iiif\Presentation\Mapping\AnnotationMapper;
use Pcw\Iiif\Presentation\Mapping\AnnotationMappingConfig;
use Pcw\Iiif\Presentation\Mapping\AnnotationParser;
use Pcw\Iiif\Presentation\Mapping\IncompleteMedia;
use Pcw\Iiif\Presentation\Mapping\ManifestMapper;
use Pcw\Iiif\Presentation\Mapping\MappingConfig;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResult;
use Pcw\Iiif\Presentation\Mapping\ResourceMapping;
use Pcw\Iiif\Presentation\Mapping\TemplateIdStrategy;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\CanvasSegment;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Parser\PresentationParser;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Validation\Validator;
use PHPUnit\Framework\TestCase;

final class SelectorsAndAnnotationFeaturesTest extends TestCase
{
    public function testRefinedBySelectorChainsSerializeParseAndValidate(): void
    {
        $svg = SvgSelector::create('<svg xmlns="http://www.w3.org/2000/svg"><rect x="10" y="20" width="100" height="50"/></svg>');
        $time = FragmentSelector::time(12.5, 25.0);
        $chained = $svg->withRefinedBy($time);

        // Original selector remains immutable
        self::assertNull($svg->getRefinedBy());
        self::assertSame($time, $chained->getRefinedBy());
        self::assertNull($chained->withRefinedBy(null)->getRefinedBy());

        // Refined FragmentSelector cannot collapse to a bare URI fragment
        $refinedFragment = FragmentSelector::xywh(0, 0, 100, 100)->withRefinedBy($time);
        self::assertNull($refinedFragment->toFragment());
        self::assertSame('xywh=0,0,100,100', FragmentSelector::xywh(0, 0, 100, 100)->toFragment());

        $annotation = Annotation::create('https://example.org/anno/1', Motivation::Commenting)
            ->setBody(TextualBody::create('Spatial + temporal annotation on video'))
            ->setTarget(SpecificResource::create('https://example.org/canvas/1')->setSelector($chained));

        $serializer = new Serializer();
        $data = $serializer->normalize($annotation);
        self::assertSame('SvgSelector', $data['target']['selector']['type']);
        self::assertSame('FragmentSelector', $data['target']['selector']['refinedBy']['type']);
        self::assertSame('t=12.5,25', $data['target']['selector']['refinedBy']['value']);

        $parsed = (new PresentationParser())->parseAnnotation($serializer->serialize($annotation), strict: true);
        self::assertSame($data, $serializer->normalize($parsed));
    }

    public function testTextPositionCssAndRangeSelectorsRoundTrip(): void
    {
        $pos = TextPositionSelector::create(10, 42);
        self::assertSame(10, $pos->getStart());
        self::assertSame(42, $pos->getEnd());
        self::assertNull($pos->toFragment());

        $css = CssSelector::create('article > p.intro');
        self::assertSame('article > p.intro', $css->getValue());
        self::assertNull($css->toFragment());

        $range = RangeSelector::create(
            CssSelector::create('#chapter-1'),
            TextQuoteSelector::create('The End'),
        )->withRefinedBy(TextPositionSelector::create(0, 100));
        self::assertInstanceOf(CssSelector::class, $range->getStartSelector());
        self::assertInstanceOf(TextQuoteSelector::class, $range->getEndSelector());
        self::assertInstanceOf(TextPositionSelector::class, $range->getRefinedBy());
        self::assertNull($range->toFragment());

        $annotation = Annotation::create('https://example.org/anno/2', Motivation::Commenting)
            ->setBody(TextualBody::create('Selector showcase'))
            ->setTarget(
                SpecificResource::create('https://example.org/text/1')
                    ->addSelector($pos)
                    ->addSelector($css)
                    ->addSelector($range),
            );

        $serializer = new Serializer();
        $data = $serializer->normalize($annotation);
        self::assertCount(3, $data['target']['selector']);
        self::assertSame('TextPositionSelector', $data['target']['selector'][0]['type']);
        self::assertSame('CssSelector', $data['target']['selector'][1]['type']);
        self::assertSame('RangeSelector', $data['target']['selector'][2]['type']);
        self::assertSame('TextPositionSelector', $data['target']['selector'][2]['refinedBy']['type']);

        $parsed = (new PresentationParser())->parseAnnotation($serializer->serialize($annotation), strict: true);
        self::assertSame($data, $serializer->normalize($parsed));
    }

    public function testTextPositionSelectorRejectsInvalidBounds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TextPositionSelector::create(10, 5);
    }

    public function testCssSelectorRejectsBlankValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CssSelector::create('   ');
    }

    public function testAnnotationCanonicalViaAndBodyValueRoundTripAndValidation(): void
    {
        $annotation = Annotation::create('https://example.org/anno/3', Motivation::Commenting)
            ->setCanonical('https://canonical.example.org/anno/3')
            ->addVia('https://source-a.example.org/anno/3')
            ->addVia('https://source-b.example.org/anno/3')
            ->setBodyValue('Plain string body value')
            ->setTarget('https://example.org/canvas/1');

        self::assertSame('https://canonical.example.org/anno/3', $annotation->getCanonical());
        self::assertSame(['https://source-a.example.org/anno/3', 'https://source-b.example.org/anno/3'], $annotation->getVia());
        self::assertSame('Plain string body value', $annotation->getBodyValue());

        // bodyValue satisfies the annotation-body requirement without needing a TextualBody object
        $validator = new Validator();
        self::assertSame([], $validator->validate($annotation));

        $serializer = new Serializer();
        $data = $serializer->normalize($annotation);
        self::assertSame('https://canonical.example.org/anno/3', $data['canonical']);
        self::assertSame(['https://source-a.example.org/anno/3', 'https://source-b.example.org/anno/3'], $data['via']);
        self::assertSame('Plain string body value', $data['bodyValue']);

        $parsed = (new PresentationParser())->parseAnnotation($serializer->serialize($annotation), strict: true);
        self::assertSame($data, $serializer->normalize($parsed));

        // Single via serializes as string; clearVia removes it
        $annotation->setVia('https://single.example.org/anno/3');
        self::assertSame('https://single.example.org/anno/3', $serializer->normalize($annotation)['via']);
        $annotation->clearVia();
        self::assertArrayNotHasKey('via', $serializer->normalize($annotation));

        // Invalid canonical and via URIs fail validation
        $bad = Annotation::create('https://example.org/anno/4', Motivation::Commenting)
            ->setCanonical('not-a-uri')
            ->addVia('ftp://example.org/source')
            ->setBodyValue('Hi')
            ->setTarget('https://example.org/canvas/1');
        $rules = array_map(static fn ($v): string => $v->rule, $validator->validate($bad));
        self::assertContains('annotation-canonical-uri', $rules);
        self::assertContains('annotation-via-uri', $rules);
    }

    public function testAnnotationParserAndMapperSupportImageApiSelectorAndCanvasSegment(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $config = AnnotationMappingConfig::create()
            ->item('field_item')
            ->key('uuid')
            ->motivation('field_motivation')
            ->targetCanvas('field_canvas')
            ->selector('field_selector_value', 'field_selector_type')
            ->body(['en' => 'field_body_en']);

        $parser = new AnnotationParser($ids, $config);
        $mapper = new AnnotationMapper($ids, $config);
        $manifest = Manifest::create('https://example.org/iiif/manifest/42', ['en' => ['Test']])
            ->addItem(Canvas::forContent('https://example.org/iiif/manifest/42/canvas/c1', Image::create('https://example.org/img.jpg', 'image/jpeg', 1000, 800)));

        // ImageApiSelector round-trip through AnnotationParser -> AnnotationMapper
        $fields = $parser->parse([
            'id' => 'https://example.org/iiif/manifest/42/annotation/a1',
            'type' => 'Annotation',
            'motivation' => 'commenting',
            'body' => [['type' => 'TextualBody', 'value' => 'Rotated detail', 'language' => 'en', 'format' => 'text/plain']],
            'target' => [
                'type' => 'SpecificResource',
                'source' => ['id' => 'https://example.org/iiif/manifest/42/canvas/c1', 'type' => 'Canvas'],
                'selector' => ['type' => 'ImageApiSelector', 'region' => '100,200,300,400', 'rotation' => '90'],
            ],
        ], 42, $manifest);

        self::assertSame([['value' => 'image-api']], $fields['field_selector_type']);
        self::assertSame([['value' => '{"region":"100,200,300,400","rotation":"90"}']], $fields['field_selector_value']);

        $fields['uuid'] = [['value' => 'a1']];
        $mapped = $mapper->map($fields);
        $target = $mapped->getTargets()[0];
        self::assertInstanceOf(SpecificResource::class, $target);
        $selector = $target->getSelectors()[0];
        self::assertInstanceOf(ImageApiSelector::class, $selector);
        self::assertSame('100,200,300,400', $selector->getRegion());
        self::assertSame('90', $selector->getRotation());

        // CanvasSegment target object ({id: "...#t=10,25", type: "Canvas"})
        $segment = CanvasSegment::create('https://example.org/iiif/manifest/42/canvas/c1', 10.0, 25.0);
        $segmentFields = $parser->parse([
            'id' => 'https://example.org/iiif/manifest/42/annotation/a2',
            'type' => 'Annotation',
            'motivation' => 'commenting',
            'body' => [['type' => 'TextualBody', 'value' => 'Clip note', 'language' => 'en', 'format' => 'text/plain']],
            'target' => ['id' => $segment->getId(), 'type' => 'Canvas'],
        ], 42, $manifest);

        self::assertSame([['value' => 'c1']], $segmentFields['field_canvas']);
        self::assertSame([['value' => 'fragment']], $segmentFields['field_selector_type']);
        self::assertSame([['value' => 't=10,25']], $segmentFields['field_selector_value']);
    }

    public function testInputParserAndResourceMappingAreStatelessAndReentrant(): void
    {
        // Compile-time guarantee: no mutable per-call properties on these classes
        self::assertTrue((new \ReflectionClass(PresentationInput::class))->isReadOnly());
        self::assertTrue((new \ReflectionClass(AnnotationParser::class))->isReadOnly());
        self::assertTrue((new \ReflectionClass(ResourceMapping::class))->isReadOnly());

        // PresentationInput: failing call followed by clean call does not leak violations
        $input = new PresentationInput();
        $bad = $input->collection(['type' => 'Collection', 'id' => 'not-a-uri']);
        self::assertFalse($bad->isValid());
        self::assertNotEmpty($bad->violations);

        $good = $input->collection([
            'id' => 'https://example.org/collection/1',
            'type' => 'Collection',
            'label' => ['en' => ['Clean']],
            'items' => [],
        ]);
        self::assertTrue($good->isValid());
        self::assertSame([], $good->violations);

        // AnnotationParser: failing call followed by clean call does not leak problems
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $config = AnnotationMappingConfig::create()
            ->item('field_item')
            ->motivation('field_motivation')
            ->targetCanvas('field_canvas')
            ->body(['en' => 'field_body_en']);
        $parser = new AnnotationParser($ids, $config);

        try {
            $parser->parse(['type' => 'Annotation', 'motivation' => 'commenting', 'target' => 'https://other.org/bad', 'extra' => 1]);
            self::fail('Expected InvalidResourceException');
        } catch (InvalidResourceException $e) {
            self::assertNotEmpty($e->violations());
        }

        $okFields = $parser->parse([
            'type' => 'Annotation',
            'motivation' => 'commenting',
            'body' => [['type' => 'TextualBody', 'value' => 'Valid', 'language' => 'en', 'format' => 'text/plain']],
            'target' => 'https://example.org/iiif/manifest/1/canvas/c1',
        ]);
        self::assertSame([['value' => 'Valid']], $okFields['field_body_en']);

        // ManifestMapper using stateless ResourceMapping: warning call followed by clean call clears issues
        $media = new class implements MediaResolver {
            public function resolve(string $field, array $reference): ?MediaResult
            {
                if (($reference['target_id'] ?? null) === 'broken') {
                    IncompleteResourceException::assertComplete('Image', 'https://example.org/broken.jpg', ['width' => null]);
                }

                return MediaResult::create('ok', Image::create('https://example.org/ok.jpg', 'image/jpeg', 800, 600));
            }
        };
        $mapConfig = MappingConfig::create()
            ->defaultLanguage('en')
            ->label('title')
            ->canvases('media')
            ->incompleteMedia(IncompleteMedia::Skip);
        $mapper = new ManifestMapper($ids, $mapConfig, $media);

        $mapper->map([
            'nid' => [['value' => 1]],
            'title' => [['value' => 'With warning']],
            'media' => [['target_id' => 'broken'], ['target_id' => 'ok']],
        ]);
        self::assertCount(1, $mapper->issues());

        $mapper->map([
            'nid' => [['value' => 2]],
            'title' => [['value' => 'Clean']],
            'media' => [['target_id' => 'ok']],
        ]);
        self::assertSame([], $mapper->issues());
    }
}
