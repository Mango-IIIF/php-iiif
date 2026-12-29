<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Input\PresentationInput;
use Pcw\Iiif\Presentation\Model\AnnotationPage;
use Pcw\Iiif\Presentation\Model\Canvas;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Content\Video;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Range;
use Pcw\Iiif\Presentation\Search\SearchResponse;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Validation\Validator;
use PHPUnit\Framework\TestCase;

final class EditorCompatibilityTest extends TestCase
{
    private const EXTERNAL_MANIFEST = 'https://external.example/iiif/manifest';
    private const EXTERNAL_CANVAS = 'https://external.example/iiif/canvas/1';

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

    public function testEmptyAnnotationPageAndSearchResponseIncludeItemsArray(): void
    {
        $serializer = new Serializer();
        $validator = new Validator();
        $pageId = 'https://example.org/iiif/3/item/42/annotations';
        $page = AnnotationPage::create($pageId);

        self::assertSame([], $validator->validate($page));
        $normalized = $serializer->normalize($page, new SerializationOptions(strict: true));
        self::assertArrayHasKey('items', $normalized);
        self::assertSame([], $normalized['items']);
        self::assertStringContainsString('"items":[]', $serializer->serialize($page));

        $manifest = Manifest::create('https://example.org/iiif/3/item/42/manifest', 'An item')
            ->addItem(Canvas::create('https://example.org/iiif/3/item/42/canvas/1', 100, 100))
            ->addAnnotationPage($page);

        $referenced = $serializer->normalize($manifest, new SerializationOptions(embedAnnotations: false, strict: true));
        self::assertSame([['id' => $pageId, 'type' => 'AnnotationPage']], $referenced['annotations']);

        $embedded = $serializer->normalize($manifest, new SerializationOptions(embedAnnotations: true, strict: true));
        self::assertSame([], $embedded['annotations'][0]['items']);

        $search = SearchResponse::create('https://example.org/iiif/3/item/42/search?q=none');
        $searchJson = $serializer->normalize($search, new SerializationOptions(strict: true));
        self::assertArrayHasKey('items', $searchJson);
        self::assertSame([], $searchJson['items']);
    }

    public function testAnnotationPagesCanBeEmbeddedOrReferencedOneByOne(): void
    {
        $serializer = new Serializer();
        $manifestId = 'https://example.org/iiif/3/item/42/manifest';
        $canvas = Canvas::forContent(
            'https://example.org/iiif/3/item/42/canvas/1',
            Video::create('https://example.org/video.mp4', 'video/mp4', 640, 480, 25),
        )->addTranscript(Text::create('https://example.org/en.vtt', 'text/vtt')->addLanguage('en'));
        $comments = AnnotationPage::create('https://example.org/iiif/3/item/42/annotations')->referenced();
        $manifest = Manifest::create($manifestId, 'An item')->addItem($canvas)->addAnnotationPage($comments);

        foreach ([true, false] as $embed) {
            $json = $serializer->normalize($manifest, new SerializationOptions(embedAnnotations: $embed, strict: true));
            self::assertSame([['id' => $comments->getId(), 'type' => 'AnnotationPage']], $json['annotations']);
            $page = $json['items'][0]['annotations'][0];
            self::assertSame('https://example.org/iiif/3/item/42/canvas/1/page/supplementing', $page['id']);
            self::assertSame('https://example.org/en.vtt', $page['items'][0]['body']['id']);
        }

        self::assertSame([], $serializer->normalize($comments)['items']);

        $plain = AnnotationPage::create('https://example.org/iiif/3/item/42/page/other');
        $other = Manifest::create($manifestId, 'An item')->addItem(Canvas::create('https://example.org/c/1', 10, 10))->addAnnotationPage($plain);
        self::assertSame(['id' => $plain->getId(), 'type' => 'AnnotationPage'], $serializer->normalize($other)['annotations'][0]);
        self::assertSame([], $serializer->normalize($other, new SerializationOptions(embedAnnotations: true))['annotations'][0]['items']);
        $plain->embedded();
        self::assertArrayHasKey('items', $serializer->normalize($other)['annotations'][0]);
        $plain->embedAsConfigured();
        self::assertNull($plain->getEmbedding());
        self::assertArrayNotHasKey('items', $serializer->normalize($other)['annotations'][0]);

        $named = Canvas::create('https://example.org/c/2', duration: 10)
            ->addTranscript(Text::create('https://example.org/cy.vtt', 'text/vtt'), pageId: 'https://example.org/c/2/transcripts');
        self::assertArrayNotHasKey('items', $serializer->normalize($named)['annotations'][0]);

        $this->expectException(InvalidArgumentException::class);
        AnnotationPage::create()->referenced();
    }

    public function testTextQuoteSelectorFromMatchTrimsContextToWordBoundaries(): void
    {
        $welsh = "Ond rhannau o dyrau a muriau'r castell sy'n sefyll heddiw. Fe'i dinistrwyd yn 1295.";
        $match = TextQuoteSelector::fromMatch($welsh, 'castell', context: 30);
        self::assertNotNull($match);
        self::assertSame('castell', $match->getExact());
        self::assertSame("rhannau o dyrau a muriau'r ", $match->getPrefix());
        self::assertSame(" sy'n sefyll heddiw. Fe'i", $match->getSuffix());
        self::assertStringContainsString(($match->getPrefix() ?? '') . $match->getExact() . ($match->getSuffix() ?? ''), $welsh);

        $short = 'The lighthouse before it was rebuilt';
        $shortMatch = TextQuoteSelector::fromMatch($short, 'lighthouse', context: 30);
        self::assertNotNull($shortMatch);
        self::assertSame('The ', $shortMatch->getPrefix());
        self::assertSame(' before it was rebuilt', $shortMatch->getSuffix());

        $boundary = 'alpha beta gamma target delta epsilon zeta';
        $boundaryMatch = TextQuoteSelector::fromMatch($boundary, 'target', context: 11);
        self::assertNotNull($boundaryMatch);
        self::assertSame('beta gamma ', $boundaryMatch->getPrefix());
        self::assertSame(' delta', $boundaryMatch->getSuffix());

        $punct = 'Much earlier text. The castell stood on the hill. Later it fell.';
        $punctMatch = TextQuoteSelector::fromMatch($punct, 'castell', context: 18);
        self::assertNotNull($punctMatch);
        self::assertSame('earlier text. The ', $punctMatch->getPrefix());
        self::assertSame(' stood on the hill', $punctMatch->getSuffix());

        $contraction = "Y castell sy'n sefyll heddiw. Fe'i dinistrwyd.";
        $cutBeforeApostrophe = TextQuoteSelector::fromMatch($contraction, 'castell', context: 23);
        self::assertNotNull($cutBeforeApostrophe);
        self::assertSame(" sy'n sefyll heddiw.", $cutBeforeApostrophe->getSuffix());
        $cutAfterApostrophe = TextQuoteSelector::fromMatch($contraction, 'castell', context: 24);
        self::assertNotNull($cutAfterApostrophe);
        self::assertSame(" sy'n sefyll heddiw.", $cutAfterApostrophe->getSuffix());

        $tiny = TextQuoteSelector::fromMatch('one two three', 'two', context: 2);
        self::assertNotNull($tiny);
        self::assertNull($tiny->getPrefix());
        self::assertNull($tiny->getSuffix());

        $longWord = 'Llanfairpwllgwyngyllgogerychwyrndrobwllllantysiliogogogoch';
        $longMatch = TextQuoteSelector::fromMatch($longWord, 'chwyrn', context: 6);
        self::assertNotNull($longMatch);
        self::assertSame('gogery', $longMatch->getPrefix());
        self::assertSame('drobwl', $longMatch->getSuffix());

        $zero = TextQuoteSelector::fromMatch($short, 'lighthouse', context: 0);
        self::assertNotNull($zero);
        self::assertSame('lighthouse', $zero->getExact());
        self::assertNull($zero->getPrefix());
        self::assertNull($zero->getSuffix());
    }

    public function testTranscriptBodyUsesSingleLanguageStringAndRenderingUsesArray(): void
    {
        $canvas = Canvas::forContent(
            'https://example.org/iiif/3/item/574604/canvas/8',
            Video::create('https://stream.example.org/video.m3u8', 'application/vnd.apple.mpegurl', 1280, 720, 846.64),
        );
        $canvas->addTranscript(
            Text::create('https://example.org/storage/transcripts/574604-en.vtt', 'text/vtt')
                ->addLanguage('en')
                ->setLabel(['en' => 'English transcript']),
        );
        $canvas->addRendering(
            'https://example.org/storage/transcripts/574604-en.vtt',
            ['en' => 'English transcript'],
            'text/vtt',
            language: 'en',
        );

        $manifest = Manifest::create('https://example.org/iiif/3/item/574604/manifest', ['en' => 'Interview'])
            ->addItem($canvas);
        $normalized = (new Serializer())->normalize($manifest, new SerializationOptions(embedAnnotations: true, strict: true));

        self::assertSame('en', $normalized['items'][0]['annotations'][0]['items'][0]['body']['language']);
        self::assertSame(['en'], $normalized['items'][0]['rendering'][0]['language']);

        $bilingual = Text::create('https://example.org/storage/transcripts/both.vtt', 'text/vtt')
            ->addLanguage('en')
            ->addLanguage('cy');
        $multiCanvas = Canvas::create('https://example.org/iiif/3/item/1/canvas/1', duration: 10)
            ->addTranscript($bilingual);
        $multiNormalized = (new Serializer())->normalize($multiCanvas, new SerializationOptions(embedAnnotations: true));
        self::assertSame(['en', 'cy'], $multiNormalized['annotations'][0]['items'][0]['body']['language']);
    }
}
