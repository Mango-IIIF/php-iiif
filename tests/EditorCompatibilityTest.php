<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Exception\InvalidResourceException;
use Pcw\Iiif\Presentation\Input\PresentationInput;
use Pcw\Iiif\Presentation\Mapping\AnnotationMapper;
use Pcw\Iiif\Presentation\Mapping\AnnotationMappingConfig;
use Pcw\Iiif\Presentation\Mapping\AnnotationParser;
use Pcw\Iiif\Presentation\Mapping\TemplateIdStrategy;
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

    public function testModerationStatusIsMappedValidatedAndIgnoredOnParse(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $config = self::config()->status('moderation_state', ['pending' => 'Draft', 'rejected' => 'Rejected']);
        $mapper = new AnnotationMapper($ids, $config);
        $parser = new AnnotationParser($ids, $config);
        $serializer = new Serializer();
        $validator = new Validator();

        $base = [
            'item' => 42,
            'motivation' => 'commenting',
            'target_canvas' => '30',
            'selector' => 'xywh=pixel:10,20,30,40',
            'text_en' => 'Preparing the meal on the rocks.',
        ];
        $pending = $base + ['nid' => 1, 'moderation_state' => 'pending'];
        $rejected = $base + ['nid' => 2, 'moderation_state' => 'rejected'];
        $published = $base + ['nid' => 3, 'moderation_state' => 'published'];
        $unset = $base + ['nid' => 4];

        $pendingAnn = $mapper->map($pending);
        $rejectedAnn = $mapper->map($rejected);
        $publishedAnn = $mapper->map($published);
        $unsetAnn = $mapper->map($unset);

        self::assertSame('Draft', $pendingAnn->getStatus());
        self::assertSame('Rejected', $rejectedAnn->getStatus());
        self::assertNull($publishedAnn->getStatus());
        self::assertNull($unsetAnn->getStatus());

        $pendingJson = $serializer->normalize($pendingAnn, new SerializationOptions(strict: true));
        $rejectedJson = $serializer->normalize($rejectedAnn, new SerializationOptions(strict: true));
        $publishedJson = $serializer->normalize($publishedAnn, new SerializationOptions(strict: true));
        $unsetJson = $serializer->normalize($unsetAnn, new SerializationOptions(strict: true));

        self::assertSame('Draft', $pendingJson['schema:creativeWorkStatus']);
        self::assertSame('Rejected', $rejectedJson['schema:creativeWorkStatus']);
        self::assertArrayNotHasKey('schema:creativeWorkStatus', $publishedJson);
        self::assertArrayNotHasKey('schema:creativeWorkStatus', $unsetJson);

        $pages = $mapper->mapPages([$pending, $rejected, $published], AnnotationMapper::GROUP_BY_ITEM);
        $page = $pages[42];
        self::assertSame([], $validator->validate($page));
        self::assertTrue($validator->isValid($page));
        $pageJson = $serializer->normalize($page, new SerializationOptions(strict: true));
        self::assertSame('Draft', $pageJson['items'][0]['schema:creativeWorkStatus']);
        self::assertSame('Rejected', $pageJson['items'][1]['schema:creativeWorkStatus']);
        self::assertArrayNotHasKey('schema:creativeWorkStatus', $pageJson['items'][2]);

        $expectedFields = $parser->parse($publishedJson);
        self::assertArrayNotHasKey('moderation_state', $expectedFields);
        self::assertSame($expectedFields, $parser->parse($pendingJson));
        self::assertSame($expectedFields, $parser->parse($rejectedJson));

        foreach (['http://schema.org/creativeWorkStatus', 'https://schema.org/creativeWorkStatus'] as $iri) {
            $expanded = $publishedJson + [$iri => 'Draft'];
            self::assertSame($expectedFields, $parser->parse($expanded));
        }

        $parserWithoutStatus = new AnnotationParser($ids, self::config());
        self::assertSame($expectedFields, $parserWithoutStatus->parse($pendingJson));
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
            // The item's page is served at its own URL: always a reference, even though it's empty.
            self::assertSame([['id' => $comments->getId(), 'type' => 'AnnotationPage']], $json['annotations']);
            // The transcript's page has no URL of its own: always in full.
            $page = $json['items'][0]['annotations'][0];
            self::assertSame('https://example.org/iiif/3/item/42/canvas/1/page/supplementing', $page['id']);
            self::assertSame('https://example.org/en.vtt', $page['items'][0]['body']['id']);
        }

        // Served on its own, a referenced page is written in full.
        self::assertSame([], $serializer->normalize($comments)['items']);

        // Pages left to the options follow them.
        $plain = AnnotationPage::create('https://example.org/iiif/3/item/42/page/other');
        $other = Manifest::create($manifestId, 'An item')->addItem(Canvas::create('https://example.org/c/1', 10, 10))->addAnnotationPage($plain);
        self::assertSame(['id' => $plain->getId(), 'type' => 'AnnotationPage'], $serializer->normalize($other)['annotations'][0]);
        self::assertSame([], $serializer->normalize($other, new SerializationOptions(embedAnnotations: true))['annotations'][0]['items']);
        $plain->embedded();
        self::assertArrayHasKey('items', $serializer->normalize($other)['annotations'][0]);
        $plain->embedAsConfigured();
        self::assertNull($plain->getEmbedding());
        self::assertArrayNotHasKey('items', $serializer->normalize($other)['annotations'][0]);

        // A transcript page with an ID of the caller's choosing follows the options.
        $named = Canvas::create('https://example.org/c/2', duration: 10)
            ->addTranscript(Text::create('https://example.org/cy.vtt', 'text/vtt'), pageId: 'https://example.org/c/2/transcripts');
        self::assertArrayNotHasKey('items', $serializer->normalize($named)['annotations'][0]);

        $this->expectException(\Pcw\Iiif\Presentation\Exception\InvalidArgumentException::class);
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

        // Short text where neither side is truncated keeps both ends verbatim.
        $short = 'The lighthouse before it was rebuilt';
        $shortMatch = TextQuoteSelector::fromMatch($short, 'lighthouse', context: 30);
        self::assertNotNull($shortMatch);
        self::assertSame('The ', $shortMatch->getPrefix());
        self::assertSame(' before it was rebuilt', $shortMatch->getSuffix());

        // Cut landing on a word boundary keeps the complete boundary word without outer spaces.
        $boundary = 'alpha beta gamma target delta epsilon zeta';
        $boundaryMatch = TextQuoteSelector::fromMatch($boundary, 'target', context: 11);
        self::assertNotNull($boundaryMatch);
        self::assertSame('beta gamma ', $boundaryMatch->getPrefix());
        self::assertSame(' delta', $boundaryMatch->getSuffix());

        // Cut landing right before sentence punctuation preserves the complete word.
        $punct = 'Much earlier text. The castell stood on the hill. Later it fell.';
        $punctMatch = TextQuoteSelector::fromMatch($punct, 'castell', context: 18);
        self::assertNotNull($punctMatch);
        self::assertSame('earlier text. The ', $punctMatch->getPrefix());
        self::assertSame(' stood on the hill', $punctMatch->getSuffix());

        // Cut inside a Welsh apostrophe contraction drops the broken contraction.
        $contraction = "Y castell sy'n sefyll heddiw. Fe'i dinistrwyd.";
        $cutBeforeApostrophe = TextQuoteSelector::fromMatch($contraction, 'castell', context: 23);
        self::assertNotNull($cutBeforeApostrophe);
        self::assertSame(" sy'n sefyll heddiw.", $cutBeforeApostrophe->getSuffix());
        $cutAfterApostrophe = TextQuoteSelector::fromMatch($contraction, 'castell', context: 24);
        self::assertNotNull($cutAfterApostrophe);
        self::assertSame(" sy'n sefyll heddiw.", $cutAfterApostrophe->getSuffix());

        // Very small context where only a partial word fits drops the fragment cleanly.
        $tiny = TextQuoteSelector::fromMatch('one two three', 'two', context: 2);
        self::assertNotNull($tiny);
        self::assertNull($tiny->getPrefix());
        self::assertNull($tiny->getSuffix());

        // A single long word with no spaces keeps its context window rather than discarding everything.
        $longWord = 'Llanfairpwllgwyngyllgogerychwyrndrobwllllantysiliogogogoch';
        $longMatch = TextQuoteSelector::fromMatch($longWord, 'chwyrn', context: 6);
        self::assertNotNull($longMatch);
        self::assertSame('gogery', $longMatch->getPrefix());
        self::assertSame('drobwl', $longMatch->getSuffix());

        // Zero context yields no prefix or suffix.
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

    public function testAnnotationVersionAndEntityTimestampMatchForConcurrencyChecks(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif/3/item');
        $config = self::config()->created('created')->modified('changed');
        $parser = new AnnotationParser($ids, $config);
        $mapper = new AnnotationMapper($ids, $config);

        $entity = [
            'nid' => [['value' => 7]],
            'item' => [['target_id' => 42]],
            'motivation' => [['value' => 'commenting']],
            'target_canvas' => [['value' => 'c1']],
            'text_en' => [['value' => 'Hello']],
            'created' => [['value' => 1700000000]],
            'changed' => [['value' => 1700000500]],
        ];

        $stored = $mapper->timestamp($entity);
        self::assertNotNull($stored);
        self::assertSame(1700000500, $stored->getTimestamp());

        $serialized = (new Serializer())->normalize($mapper->map($entity));
        $clientVersion = $parser->version($serialized);
        self::assertNotNull($clientVersion);
        self::assertSame($stored->getTimestamp(), $clientVersion->getTimestamp());

        // Falls back to created when modified is omitted (unmodified annotation).
        $unmodifiedEntity = [...$entity, 'changed' => [['value' => 1700000000]]];
        $unmodifiedSerialized = (new Serializer())->normalize($mapper->map($unmodifiedEntity));
        self::assertArrayNotHasKey('modified', $unmodifiedSerialized);
        self::assertSame(1700000000, $parser->version($unmodifiedSerialized)?->getTimestamp());
        self::assertSame(1700000000, AnnotationParser::parseTimestamp('1700000000')?->getTimestamp());
        self::assertNull(AnnotationParser::parseTimestamp('not-a-date'));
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
