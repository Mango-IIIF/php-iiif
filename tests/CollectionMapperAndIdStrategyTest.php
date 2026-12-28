<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Mapping\CollectionMapper;
use Pcw\Iiif\Presentation\Mapping\ManifestMapper;
use Pcw\Iiif\Presentation\Mapping\MappingConfig;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResult;
use Pcw\Iiif\Presentation\Mapping\TemplateIdStrategy;
use Pcw\Iiif\Presentation\Model\Content\Image;
use PHPUnit\Framework\TestCase;

final class CollectionMapperAndIdStrategyTest extends TestCase
{
    public function testTemplateIdStrategyDefaultsCustomOverridesAndParsing(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif/');

        self::assertSame('https://example.org/iiif/manifest/42', $ids->manifest(42));
        self::assertSame('https://example.org/iiif/manifest/42/canvas/p1', $ids->canvas(42, 'p1'));
        self::assertSame('https://example.org/iiif/manifest/42/annotation/a%201', $ids->annotation(42, 'a 1'));
        self::assertSame('https://example.org/iiif/manifest/42/page/comments', $ids->annotationPage(42, 'comments'));
        self::assertSame('https://example.org/iiif/collection/7', $ids->collection(7));
        self::assertSame('https://example.org/iiif/manifest/42/search', $ids->search(42));
        self::assertSame('https://example.org/iiif/manifest/42/autocomplete', $ids->autocomplete(42));

        self::assertSame('42', $ids->parseManifest('https://example.org/iiif/manifest/42'));
        self::assertNull($ids->parseManifest('https://other.org/iiif/manifest/42'));
        self::assertSame(['item' => '42', 'key' => 'p1'], $ids->parseCanvas('https://example.org/iiif/manifest/42/canvas/p1'));
        self::assertSame(['item' => '42', 'key' => 'a 1'], $ids->parseAnnotation('https://example.org/iiif/manifest/42/annotation/a%201'));
        self::assertNull($ids->parseCanvas('https://example.org/iiif/manifest/42/page/comments'));

        $custom = new TemplateIdStrategy('https://archive.example', [
            'manifest' => '{base}/objects/{item}/manifest.json',
            'collection' => '{base}/sets/{item}.json',
        ]);
        self::assertSame('https://archive.example/objects/abc/manifest.json', $custom->manifest('abc'));
        self::assertSame('https://archive.example/sets/set-1.json', $custom->collection('set-1'));
        self::assertSame('abc', $custom->parseManifest('https://archive.example/objects/abc/manifest.json'));
    }

    public function testTemplateIdStrategyRejectsUnknownOverride(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TemplateIdStrategy('https://example.org', ['bogus' => '{base}/{item}']);
    }

    public function testCollectionMapperMapsMembersInOrderAndWithTranslations(): void
    {
        $ids = new TemplateIdStrategy('https://example.org/iiif');
        $media = new class implements MediaResolver {
            public function resolve(string $field, array $reference): ?MediaResult
            {
                $key = (string) ($reference['target_id'] ?? 'media');

                return MediaResult::create(
                    $key,
                    Image::create("https://example.org/images/{$key}.jpg", 'image/jpeg', 1200, 800),
                    Image::withoutDimensions("https://example.org/thumbs/{$key}.jpg"),
                );
            }
        };

        $itemConfig = MappingConfig::fromArray([
            'itemId' => 'nid',
            'defaultLanguage' => 'en',
            'label' => 'title',
            'canvases' => ['field_media'],
        ]);
        $manifestMapper = new ManifestMapper($ids, $itemConfig, $media);

        $collectionConfig = MappingConfig::fromArray([
            'itemId' => 'nid',
            'defaultLanguage' => 'en',
            'label' => 'title',
            'summary' => 'body',
            'members' => 'field_items',
        ]);
        $collectionMapper = new CollectionMapper($ids, $collectionConfig, $manifestMapper, $media);

        $collectionEntity = [
            'nid' => [['value' => 10]],
            'title' => [['value' => 'Welsh Castles']],
            'body' => [['value' => 'Historic castles across Wales']],
            // Intentionally reverse order from iterable below and include a missing id (999)
            'field_items' => [['target_id' => 2], ['target_id' => 999], ['target_id' => 1]],
        ];
        $member1 = ['nid' => [['value' => 1]], 'title' => [['value' => 'Caernarfon']], 'field_media' => [['target_id' => 'm1']]];
        $member2 = ['nid' => [['value' => 2]], 'title' => [['value' => 'Conwy']], 'field_media' => [['target_id' => 'm2']]];

        $collection = $collectionMapper->map($collectionEntity, [$member1, $member2]);
        self::assertSame('https://example.org/iiif/collection/10', $collection->getId());
        self::assertSame('Welsh Castles', $collection->getLabel()?->first('en'));
        self::assertSame([], $collectionMapper->issues());

        $items = $collection->getItems();
        self::assertCount(2, $items);
        self::assertSame('https://example.org/iiif/manifest/2', $items[0]->getId());
        self::assertSame('https://example.org/iiif/manifest/1', $items[1]->getId());

        // Translations mapping
        $translated = $collectionMapper->mapTranslations(
            [
                'en' => $collectionEntity,
                'cy' => [
                    'nid' => [['value' => 10]],
                    'title' => [['value' => 'Cestyll Cymru']],
                    'field_items' => [['target_id' => 2], ['target_id' => 1]],
                ],
            ],
            [
                [
                    'en' => $member1,
                    'cy' => ['nid' => [['value' => 1]], 'title' => [['value' => 'Castell Caernarfon']]],
                ],
                [
                    'en' => $member2,
                    'cy' => ['nid' => [['value' => 2]], 'title' => [['value' => 'Castell Conwy']]],
                ],
            ],
        );

        self::assertSame('Cestyll Cymru', $translated->getLabel()?->first('cy'));
        self::assertSame('Castell Conwy', $translated->getItems()[0]->getLabel()?->first('cy'));

        // Without a members field, preserves iterable order directly
        $noMemberFieldConfig = MappingConfig::fromArray([
            'itemId' => 'nid',
            'defaultLanguage' => 'en',
            'label' => 'title',
        ]);
        $simpleMapper = new CollectionMapper($ids, $noMemberFieldConfig, $manifestMapper, $media);
        $simple = $simpleMapper->map(['nid' => [['value' => 11]], 'title' => [['value' => 'Simple']]], [$member1, $member2]);
        self::assertCount(2, $simple->getItems());
        self::assertSame('https://example.org/iiif/manifest/1', $simple->getItems()[0]->getId());
        self::assertSame('https://example.org/iiif/manifest/2', $simple->getItems()[1]->getId());
    }
}
