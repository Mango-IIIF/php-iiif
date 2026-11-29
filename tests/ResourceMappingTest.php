<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Exception\ExternalManifestException;
use Pcw\Iiif\Presentation\Exception\IncompleteResourceException;
use Pcw\Iiif\Presentation\Exception\MappingException;
use Pcw\Iiif\Presentation\Mapping\CollectionMapper;
use Pcw\Iiif\Presentation\Mapping\IncompleteMedia;
use Pcw\Iiif\Presentation\Mapping\ManifestMapper;
use Pcw\Iiif\Presentation\Mapping\MappingConfig;
use Pcw\Iiif\Presentation\Mapping\Resolver\MapRightsResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResult;
use Pcw\Iiif\Presentation\Mapping\Resolver\RightsResult;
use Pcw\Iiif\Presentation\Mapping\Resolver\TermResolver;
use Pcw\Iiif\Presentation\Mapping\TemplateIdStrategy;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\Manifest;
use Pcw\Iiif\Presentation\Model\Content\Image;
use Pcw\Iiif\Presentation\Model\Content\Sound;
use Pcw\Iiif\Presentation\Model\Content\Text;
use Pcw\Iiif\Presentation\Model\Content\Video;
use Pcw\Iiif\Presentation\Serializer\SerializationOptions;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\Rights;
use PHPUnit\Framework\TestCase;

final class ResourceMappingTest extends TestCase
{
    private const BASE = 'https://example.org/iiif';

    public function testCollectionAndSearchUriTemplates(): void
    {
        $ids = new TemplateIdStrategy(self::BASE . '/');
        self::assertSame(self::BASE . '/collection/a%2Fb', $ids->collection('a/b'));
        self::assertSame(self::BASE . '/manifest/42/search', $ids->search(42));
        self::assertSame(self::BASE . '/manifest/42/autocomplete', $ids->autocomplete(42));

        $custom = new TemplateIdStrategy(self::BASE, ['autocomplete' => '{base}/suggest?item={item}']);
        self::assertSame(self::BASE . '/suggest?item=a%2Fb', $custom->autocomplete('a/b'));
    }

    public function testManifestMappingCombinesTranslationsMetadataAndMedia(): void
    {
        $ids = new TemplateIdStrategy(self::BASE, ['search' => '{base}/find/{item}']);
        $config = MappingConfig::fromArray([
            'defaultLanguage' => 'en',
            'label' => 'title',
            'summary' => ['field' => 'body', 'html' => true],
            'metadata' => [['field' => 'notes', 'label' => ['en' => 'Notes']]],
            'termMetadata' => [['field' => 'tags', 'label' => ['en' => 'Tags']]],
            'requiredStatement' => ['label' => ['en' => 'Attribution'], 'value' => 'credit'],
            'navDate' => 'date',
            'navPlace' => 'location',
            'canvases' => ['audio', 'video'],
            'coverImage' => 'cover',
            'coverImageAsPlaceholder' => true,
            'search' => true,
        ])->homepage(static fn (array $entity): array => ['https://example.org/item/' . $entity['nid']]);
        $terms = new class implements TermResolver {
            public function label(array $reference): ?LanguageMap
            {
                return $reference['target_id'] === 6 ? LanguageMap::from(['en' => 'Harbour', 'cy' => 'Harbwr']) : null;
            }
        };
        $licence = 'http://creativecommons.org/licenses/by/4.0/';
        $rights = MapRightsResolver::fromField('licence', [
            'cc-by' => RightsResult::both(Rights::uri($licence), LanguageMap::none('<a href="https://example.org/licence">Licence</a>')),
        ]);
        $mapper = new ManifestMapper($ids, $config, self::media(), $terms, $rights);
        $manifest = $mapper->mapTranslations([
            'cy' => ['nid' => 5, 'title' => 'Harbwr', 'body' => '<p>Disgrifiad</p>'],
            'en' => [
                'nid' => 5, 'title' => [['value' => 'Harbour']],
                'body' => '<p onclick="bad()">At <a href="javascript:alert(1)">dawn</a></p><script>bad()</script>',
                'notes' => 'A note', 'credit' => 'Museum', 'licence' => 'cc-by', 'date' => '1920-06-25',
                'location' => [['lat' => 51.4, 'lon' => -3.1]], 'tags' => [6, 7],
                'audio' => [['target_id' => 'audio']], 'video' => [['target_id' => 'video']], 'cover' => [['target_id' => 'cover']],
            ],
        ]);
        $json = self::serialize($manifest);

        self::assertSame($ids->manifest(5), $json['id']);
        self::assertSame(['cy' => ['Harbwr'], 'en' => ['Harbour']], $json['label']);
        self::assertSame(['cy' => ['<p>Disgrifiad</p>'], 'en' => ['<p>At <a>dawn</a></p>']], $json['summary']);
        self::assertSame(['en' => ['A note']], $json['metadata'][0]['value']);
        self::assertSame(['en' => ['Harbour'], 'cy' => ['Harbwr']], $json['metadata'][1]['value']);
        self::assertSame($licence, $json['rights']);
        self::assertStringContainsString('Museum', $json['requiredStatement']['value']['en'][0]);
        self::assertStringContainsString('href="https://example.org/licence"', $json['requiredStatement']['value']['en'][0]);
        self::assertSame('1920-06-25T00:00:00Z', $json['navDate']);
        self::assertSame([-3.1, 51.4], $json['navPlace']['features'][0]['geometry']['coordinates']);
        self::assertSame('https://example.org/item/5', $json['homepage'][0]['id']);
        self::assertSame([$ids->canvas(5, 'audio'), $ids->canvas(5, 'video')], array_column($json['items'], 'id'));
        self::assertSame('https://example.org/cover.jpg', $json['thumbnail'][0]['id']);
        self::assertArrayHasKey('accompanyingCanvas', $json['items'][0]);
        self::assertArrayHasKey('placeholderCanvas', $json['items'][0]);
        self::assertArrayHasKey('placeholderCanvas', $json['items'][1]);
        self::assertSame($ids->search(5), $json['service'][0]['id']);
        self::assertSame($ids->autocomplete(5), $json['service'][0]['service'][0]['id']);
    }

    public function testDocumentsAndIncompleteMedia(): void
    {
        $config = MappingConfig::create()->label('title')->canvases('media')
            ->documents('documents', paintWhenAlone: true);
        $mapper = new ManifestMapper(new TemplateIdStrategy(self::BASE), $config, self::media());
        $item = ['nid' => 'an item', 'title' => 'Item', 'media' => ['missing'], 'documents' => ['pdf']];
        try {
            $mapper->map($item);
            self::fail('Incomplete media should throw by default');
        } catch (IncompleteResourceException $e) {
            self::assertSame(['width', 'height'], $e->missing());
        }

        $config->incompleteMedia(IncompleteMedia::Skip)->search(url: self::BASE . '/query/{item}', autocomplete: false);
        $json = self::serialize($mapper->map($item));
        self::assertSame('media[0]', $mapper->issues()[0]->path);
        self::assertSame(self::BASE . '/query/an%20item', $json['service'][0]['id']);
        self::assertArrayNotHasKey('service', $json['service'][0]);
        self::assertSame('https://example.org/document.pdf', $json['rendering'][0]['id']);
        self::assertSame(640, $json['items'][0]['width']);
        self::assertSame('application/pdf', $json['items'][0]['items'][0]['items'][0]['body']['format']);

        $item['media'] = ['video'];
        $json = self::serialize($mapper->map($item));
        self::assertSame([], $mapper->issues());
        self::assertCount(1, $json['items']);
        self::assertArrayHasKey('placeholderCanvas', $json['items'][0]);
        self::assertCount(1, $json['rendering']);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('has no mappable canvases');
        $mapper->map(['nid' => 5, 'title' => 'No media']);
    }

    public function testCollectionReferencesUseConfiguredOrderAndExternalUris(): void
    {
        $ids = new TemplateIdStrategy(self::BASE, ['collection' => '{base}/sets/{item}']);
        $memberConfig = MappingConfig::create()->itemId('node.id')->label('title')->externalManifest('external');
        $members = new ManifestMapper($ids, $memberConfig, self::media());
        $config = MappingConfig::create()->label('title')->members('items')->thumbnail('cover');
        $mapper = new CollectionMapper($ids, $config, $members, self::media());

        $internal = ['node' => [['id' => 1]], 'title' => 'A harbour'];
        $external = ['node' => [['id' => 2]], 'title' => 'Elsewhere', 'external' => [['uri' => 'https://outside.example/manifest']]];
        $collection = $mapper->map(
            ['nid' => 'ports/5', 'title' => 'Harbours', 'items' => [['target_id' => 2], ['target_id' => 1]], 'cover' => ['cover']],
            [$internal, $external],
        );
        $json = self::serialize($collection);
        self::assertSame(self::BASE . '/sets/ports%2F5', $json['id']);
        self::assertSame('https://example.org/cover.jpg', $json['thumbnail'][0]['id']);
        self::assertSame([$external['external'][0]['uri'], $ids->manifest(1)], array_column($json['items'], 'id'));
        self::assertSame(['none' => ['A harbour']], $json['items'][1]['label']);
        self::assertArrayNotHasKey('items', $json['items'][1]);
        self::assertTrue($members->hasExternalManifest($external));

        $this->expectException(ExternalManifestException::class);
        $members->map($external);
    }

    public function testCollectionTranslationsPreserveCollectionAndMemberLanguages(): void
    {
        $ids = new TemplateIdStrategy(self::BASE);
        $memberConfig = MappingConfig::create()
            ->defaultLanguage('en')
            ->label('title')
            ->coverImage('cover')
            ->externalManifest('external');
        $members = new ManifestMapper($ids, $memberConfig, self::media());
        $config = MappingConfig::create()
            ->defaultLanguage('en')
            ->label('title')
            ->summary('body', html: true)
            ->members('items')
            ->thumbnail('cover');
        $mapper = new CollectionMapper($ids, $config, $members, self::media());

        $member1 = [
            'cy' => ['nid' => 1, 'title' => 'Arbrawf Boston aderyn drycin Manaw, 1952'],
            'en' => ['nid' => 1, 'title' => 'The Manx Shearwater Boston experiment, 1952', 'cover' => ['cover']],
        ];
        $member2 = [
            'en' => ['nid' => 2, 'title' => 'External harbour', 'external' => [['uri' => 'https://outside.example/manifest']]],
            'cy' => ['nid' => 2, 'title' => 'Harbwr allanol'],
        ];
        $member3 = [
            'en' => ['nid' => 3, 'title' => 'English only item'],
        ];
        $collectionTranslations = [
            'cy' => ['nid' => 9, 'title' => 'Casgliad arfordirol', 'body' => '<p>Disgrifiad Cymraeg</p>'],
            'en' => [
                'nid' => 9,
                'title' => 'Coastal collection',
                'body' => '<p>English description</p>',
                'cover' => ['cover'],
                'items' => [['target_id' => 2], ['target_id' => 1], ['target_id' => 3]],
            ],
        ];

        $collection = $mapper->mapTranslations($collectionTranslations, [$member1, $member2, $member3]);
        $json = self::serialize($collection);

        self::assertSame($ids->collection(9), $json['id']);
        self::assertSame(['cy' => ['Casgliad arfordirol'], 'en' => ['Coastal collection']], $json['label']);
        self::assertSame(['cy' => ['<p>Disgrifiad Cymraeg</p>'], 'en' => ['<p>English description</p>']], $json['summary']);
        self::assertSame('https://example.org/cover.jpg', $json['thumbnail'][0]['id']);
        self::assertSame(
            ['https://outside.example/manifest', $ids->manifest(1), $ids->manifest(3)],
            array_column($json['items'], 'id'),
        );
        self::assertSame(['en' => ['External harbour'], 'cy' => ['Harbwr allanol']], $json['items'][0]['label']);
        self::assertSame(
            ['cy' => ['Arbrawf Boston aderyn drycin Manaw, 1952'], 'en' => ['The Manx Shearwater Boston experiment, 1952']],
            $json['items'][1]['label'],
        );
        self::assertSame('https://example.org/cover.jpg', $json['items'][1]['thumbnail'][0]['id']);
        self::assertSame(['en' => ['English only item']], $json['items'][2]['label']);

        $ref = $members->mapReferenceTranslations($member1);
        self::assertSame($ids->manifest(1), $ref->getId());
        self::assertSame(
            ['cy' => ['Arbrawf Boston aderyn drycin Manaw, 1952'], 'en' => ['The Manx Shearwater Boston experiment, 1952']],
            $ref->getLabel()?->toArray(),
        );
        self::assertSame('https://example.org/cover.jpg', $ref->getThumbnails()[0]->getId());

        $unorderedMapper = new CollectionMapper($ids, MappingConfig::create()->defaultLanguage('en')->label('title'), $members);
        $unordered = self::serialize($unorderedMapper->mapTranslations($collectionTranslations, [$member1, $member2]));
        self::assertSame([$ids->manifest(1), 'https://outside.example/manifest'], array_column($unordered['items'], 'id'));

        $this->expectException(MappingException::class);
        $mapper->mapTranslations([], []);
    }

    public function testTranscriptsAreAddedToTheRecordingCanvas(): void
    {
        $ids = new TemplateIdStrategy(self::BASE);
        $config = MappingConfig::fromArray([
            'label' => 'title',
            'canvases' => ['cover', 'media'],
            'transcripts' => [['field' => 'transcripts', 'for' => 'media', 'downloads' => true]],
        ]);
        $mapper = new ManifestMapper($ids, $config, self::media());
        $item = [
            'nid' => 7,
            'title' => 'Interview',
            'cover' => ['cover'],
            'media' => ['pdf', 'video'],   // a sized document canvas first, so the recording isn't the first canvas
            'transcripts' => [
                ['target_id' => 'vtt-en', 'langcode' => 'en'],
                ['target_id' => 'vtt-cy', 'langcode' => 'cy'],
                ['target_id' => 'vtt-fr', 'langcode' => 'de'],   // the file's own language wins
            ],
        ];

        // Serialised with the default embedAnnotations: false; the transcript page still comes out in full.
        $json = self::serialize($mapper->map($item));
        self::assertSame([], $mapper->issues());
        $video = $json['items'][2];
        self::assertSame($ids->canvas(7, 'video'), $video['id']);
        self::assertArrayNotHasKey('annotations', $json['items'][0]);
        self::assertArrayNotHasKey('annotations', $json['items'][1]);

        $annotation = $video['annotations'][0]['items'][0];
        self::assertSame('supplementing', $annotation['motivation']);
        self::assertSame($video['id'], $annotation['target']);
        self::assertSame('Choice', $annotation['body']['type']);
        self::assertSame(
            ['https://example.org/en.vtt', 'https://example.org/cy.vtt', 'https://example.org/fr.vtt'],
            array_column($annotation['body']['items'], 'id'),
        );
        self::assertSame(['en', 'cy', 'fr'], array_column($annotation['body']['items'], 'language'));
        self::assertSame(['https://example.org/en.vtt', 'https://example.org/cy.vtt', 'https://example.org/fr.vtt'], array_column($video['rendering'], 'id'));
        self::assertSame(['en' => ['English']], $video['rendering'][0]['label']);
        self::assertSame('text/vtt', $video['rendering'][0]['format']);

        // One file is written as a single body, and without downloads there is no rendering.
        $single = new ManifestMapper($ids, MappingConfig::create()->label('title')->canvases('media')->transcripts('transcripts', for: 'media'), self::media());
        $json = self::serialize($single->map(['transcripts' => [['target_id' => 'vtt-cy', 'langcode' => 'cy']]] + $item));
        $body = $json['items'][1]['annotations'][0]['items'][0]['body'];
        self::assertSame(['id' => 'https://example.org/cy.vtt', 'type' => 'Text', 'label' => ['cy' => ['Cymraeg']], 'format' => 'text/vtt', 'language' => 'cy'], $body);
        self::assertArrayNotHasKey('rendering', $json['items'][1]);

        // No transcripts, no supplementing page.
        $json = self::serialize($single->map(['transcripts' => []] + $item));
        self::assertArrayNotHasKey('annotations', $json['items'][1]);

        // No recording to put them on: skipped with a warning.
        $json = self::serialize($single->map(['media' => ['cover']] + $item));
        self::assertArrayNotHasKey('annotations', $json['items'][0]);
        self::assertSame('mapping-transcript', $single->issues()[0]->rule);

        // Something that isn't a text file.
        try {
            $single->map(['transcripts' => ['audio']] + $item);
            self::fail('A transcript that is not a Text should throw');
        } catch (MappingException $e) {
            self::assertStringContainsString('transcripts[0]', $e->getMessage());
        }

        // for: must name a canvases() field.
        $this->expectException(MappingException::class);
        (new ManifestMapper($ids, MappingConfig::create()->label('title')->canvases('media')->transcripts('transcripts', for: 'field_video'), self::media()))
            ->map($item);
    }

    public function testUntranslatedFieldsAreWrittenOnceAsLanguageNeutral(): void
    {
        $config = MappingConfig::fromArray([
            'defaultLanguage' => 'en',
            'label' => 'title',
            'metadata' => [
                ['field' => 'creator', 'label' => ['en' => 'Creator', 'cy' => 'Crëwr'], 'translatable' => false],
                ['field' => 'notes', 'label' => ['en' => 'Notes']],
            ],
            'requiredStatement' => ['label' => ['en' => 'Attribution'], 'value' => 'credit', 'translatable' => false],
            'canvases' => 'media',
        ])->metadata(static fn (array $entity): string => 'Owner ' . $entity['nid'], label: ['en' => 'Contributed by'], translatable: false)
            ->metadata(['en' => 'creator'], label: ['en' => 'Creator (English)'], translatable: false);
        $mapper = new ManifestMapper(new TemplateIdStrategy(self::BASE), $config, self::media());
        $json = self::serialize($mapper->mapTranslations([
            'en' => ['nid' => 3, 'title' => 'Harbour', 'creator' => 'Jane Jones', 'notes' => 'A note', 'credit' => 'Museum', 'media' => ['video']],
            'cy' => ['nid' => 3, 'title' => 'Harbwr', 'creator' => 'Jane Jones', 'notes' => 'Nodyn', 'credit' => 'Museum'],
        ]));

        self::assertSame(['none' => ['Jane Jones']], $json['metadata'][0]['value']);
        self::assertSame(['en' => ['A note'], 'cy' => ['Nodyn']], $json['metadata'][1]['value']);
        self::assertSame(['none' => ['Owner 3']], $json['metadata'][2]['value']);
        self::assertSame(['en' => ['Jane Jones']], $json['metadata'][3]['value']);
        self::assertSame(['none' => ['Museum']], $json['requiredStatement']['value']);

        // Read from the primary translation, not whichever comes first.
        $json = self::serialize($mapper->mapTranslations([
            'cy' => ['nid' => 3, 'title' => 'Harbwr', 'creator' => 'Siân Jones', 'credit' => 'Amgueddfa'],
            'en' => ['nid' => 3, 'title' => 'Harbour', 'creator' => 'Jane Jones', 'credit' => 'Museum', 'media' => ['video']],
        ]));
        self::assertSame(['none' => ['Jane Jones']], $json['metadata'][0]['value']);
        self::assertSame(['none' => ['Museum']], $json['requiredStatement']['value']);
    }

    public function testRequiredStatementKeepsPlainTextPlain(): void
    {
        $rights = MapRightsResolver::fromField('licence', [
            'plain' => RightsResult::statement(LanguageMap::from(['en' => 'All rights reserved'])),
            'html' => RightsResult::statement(LanguageMap::from(['en' => '<a href="https://example.org/licence">Licence</a>'])),
        ]);
        $config = MappingConfig::create()->label('title')->canvases('media')
            ->requiredStatement(['en' => 'Attribution'], ['en' => 'credit']);
        $mapper = new ManifestMapper(new TemplateIdStrategy(self::BASE), $config, self::media(), rights: $rights);
        $item = ['nid' => 1, 'title' => 'Item', 'media' => ['video']];

        $credit = "Recording © Women's Archive Wales 2014.";
        $json = self::serialize($mapper->map($item + ['credit' => $credit]));
        self::assertSame([$credit], $json['requiredStatement']['value']['en']);

        $json = self::serialize($mapper->map($item + ['credit' => $credit, 'licence' => 'plain']));
        self::assertSame([$credit . ' All rights reserved'], $json['requiredStatement']['value']['en']);

        // Plain credit, HTML licence: the joined value is HTML, so the credit's text is escaped.
        $json = self::serialize($mapper->map($item + ['credit' => $credit, 'licence' => 'html']));
        self::assertSame(
            ['<span>Recording © Women&apos;s Archive Wales 2014. <a href="https://example.org/licence">Licence</a></span>'],
            $json['requiredStatement']['value']['en'],
        );

        // A credit with markup is sanitised as HTML.
        $json = self::serialize($mapper->map($item + ['credit' => 'Photo: <b>Jane</b> & <script>x()</script>friends']));
        self::assertSame(['<span>Photo: <b>Jane</b> &amp; friends</span>'], $json['requiredStatement']['value']['en']);
        $json = self::serialize($mapper->map($item + ['credit' => 'Photo: <b>Jane</b>', 'licence' => 'html']));
        self::assertSame(
            ['<span>Photo: <b>Jane</b></span> <a href="https://example.org/licence">Licence</a>'],
            $json['requiredStatement']['value']['en'],
        );
    }

    private static function media(): MediaResolver
    {
        return new class implements MediaResolver {
            public function resolve(string $field, array $reference): ?MediaResult
            {
                $key = $reference['target_id'];
                $cover = Image::create('https://example.org/cover.jpg', 'image/jpeg', 320, 240);

                return match ($key) {
                    'audio' => MediaResult::create('audio', Sound::create('https://example.org/audio.mp3', 'audio/mpeg', 45)),
                    'video' => MediaResult::create('video', Video::create('https://example.org/video.mp4', 'video/mp4', 640, 480, 25), $cover),
                    'cover' => MediaResult::create('cover', $cover),
                    'pdf' => MediaResult::create('pdf', Text::create('https://example.org/document.pdf', 'application/pdf'), width: 640, height: 480),
                    'missing' => throw new IncompleteResourceException('Image', 'https://example.org/missing.jpg', ['width', 'height']),
                    'vtt-en' => MediaResult::create('vtt-en', Text::create('https://example.org/en.vtt', 'text/vtt')->setLabel(['en' => 'English'])),
                    'vtt-cy' => MediaResult::create('vtt-cy', Text::create('https://example.org/cy.vtt', 'text/vtt')->setLabel(['cy' => 'Cymraeg'])),
                    'vtt-fr' => MediaResult::create('vtt-fr', Text::create('https://example.org/fr.vtt', 'text/vtt')->addLanguage('fr')),
                    default => null,
                };
            }
        };
    }

    /** @return array<string, mixed> */
    private static function serialize(Manifest|Collection $resource): array
    {
        return (new Serializer())->normalize($resource, new SerializationOptions(strict: true));
    }
}
