<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\CssSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\FragmentSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\RangeSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\SvgSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextPositionSelector;
use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Annotation\Target\SpecificResource;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Input\PresentationInput;
use Pcw\Iiif\Presentation\Model\Annotation;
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

        self::assertNull($svg->getRefinedBy());
        self::assertSame($time, $chained->getRefinedBy());
        self::assertNull($chained->withRefinedBy(null)->getRefinedBy());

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

        $validator = new Validator();
        self::assertSame([], $validator->validate($annotation));

        $serializer = new Serializer();
        $data = $serializer->normalize($annotation);
        self::assertSame('https://canonical.example.org/anno/3', $data['canonical']);
        self::assertSame(['https://source-a.example.org/anno/3', 'https://source-b.example.org/anno/3'], $data['via']);
        self::assertSame('Plain string body value', $data['bodyValue']);

        $parsed = (new PresentationParser())->parseAnnotation($serializer->serialize($annotation), strict: true);
        self::assertSame($data, $serializer->normalize($parsed));

        $annotation->setVia('https://single.example.org/anno/3');
        self::assertSame('https://single.example.org/anno/3', $serializer->normalize($annotation)['via']);
        $annotation->clearVia();
        self::assertArrayNotHasKey('via', $serializer->normalize($annotation));

        $bad = Annotation::create('https://example.org/anno/4', Motivation::Commenting)
            ->setCanonical('not-a-uri')
            ->addVia('ftp://example.org/source')
            ->setBodyValue('Hi')
            ->setTarget('https://example.org/canvas/1');
        $rules = array_map(static fn ($v): string => $v->rule, $validator->validate($bad));
        self::assertContains('annotation-canonical-uri', $rules);
        self::assertContains('annotation-via-uri', $rules);
    }

    public function testPresentationInputIsStatelessAndReentrant(): void
    {
        self::assertTrue((new \ReflectionClass(PresentationInput::class))->isReadOnly());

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
    }
}
