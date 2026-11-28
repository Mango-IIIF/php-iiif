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
