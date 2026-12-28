<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Value\Behavior;
use Pcw\Iiif\Presentation\Value\Feature;
use Pcw\Iiif\Presentation\Value\LanguageMap;
use Pcw\Iiif\Presentation\Value\MetadataEntry;
use Pcw\Iiif\Presentation\Value\NavDate;
use Pcw\Iiif\Presentation\Value\NavPlace;
use Pcw\Iiif\Presentation\Value\RequiredStatement;
use Pcw\Iiif\Presentation\Value\Rights;
use Pcw\Iiif\Presentation\Value\ViewingDirection;
use PHPUnit\Framework\TestCase;

final class ValueObjectsTest extends TestCase
{
    protected function tearDown(): void
    {
        Rights::resetNamespaces();
    }

    public function testLanguageMapOperationsAndEdgeCases(): void
    {
        $empty = LanguageMap::empty();
        self::assertTrue($empty->isEmpty());
        self::assertCount(0, $empty);
        self::assertNull($empty->first('en'));
        self::assertSame([], $empty->languages());

        $map = LanguageMap::from([
            'en' => ['Hello', null, '   ', 'World'],
            'cy' => 'Helo',
            'fr' => '   ',
            'de' => null,
        ]);

        self::assertFalse($map->isEmpty());
        self::assertCount(2, $map);
        self::assertSame(['en', 'cy'], $map->languages());
        self::assertTrue($map->has('en'));
        self::assertFalse($map->has('fr'));
        self::assertSame(['Hello', 'World'], $map->get('en'));
        self::assertSame([], $map->get('fr'));
        self::assertSame('Helo', $map->first('fr', 'cy', 'en'));
        self::assertSame('Hello', $map->first('de'));

        $updated = $map->with('en', null)->with('en-GB', 'Cheerio');
        self::assertFalse($updated->has('en'));
        self::assertSame(['Cheerio'], $updated->get('en-GB'));

        $merged = $map->merge(LanguageMap::from(['en' => ['Again'], 'es' => ['Hola']]));
        self::assertSame(['Hello', 'World', 'Again'], $merged->get('en'));
        self::assertSame(['Hola'], $merged->get('es'));

        $mapped = $map->map(static fn (string $v, string $lang): string => $lang === 'cy' ? '' : strtoupper($v));
        self::assertFalse($mapped->has('cy'));
        self::assertSame(['HELLO', 'WORLD'], $mapped->get('en'));

        self::assertSame(['none' => ['1914', '1918']], LanguageMap::none('1914', ['1918', null])->toArray());
        self::assertSame(['none' => ['Plain']], LanguageMap::coerce('Plain')->toArray());
        self::assertTrue(LanguageMap::isValidLanguage('none'));
        self::assertTrue(LanguageMap::isValidLanguage('zh-Hant'));
        self::assertFalse(LanguageMap::isValidLanguage('123'));
    }

    public function testLanguageMapRejectsInvalidLanguageCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LanguageMap::from(['not_valid' => ['x']]);
    }

    public function testNavDateFormattingAndValidation(): void
    {
        $d = NavDate::fromDate(856, 3, 5);
        self::assertSame('0856-03-05T00:00:00Z', (string) $d);

        $fromOffset = NavDate::fromString('1956-10-04T10:30:00+02:00');
        self::assertSame('1956-10-04T08:30:00Z', (string) $fromOffset);

        $dt = new \DateTimeImmutable('2020-06-15 12:00:00', new \DateTimeZone('America/New_York'));
        self::assertSame('2020-06-15T16:00:00Z', (string) NavDate::fromDateTime($dt));
        self::assertSame('UTC', NavDate::fromDateTime($dt)->toDateTime()->getTimezone()->getName());
    }

    public function testNavDateRejectsInvalidDate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NavDate::fromDate(2023, 2, 29);
    }

    public function testNavDateRejectsMissingTimezone(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NavDate::fromString('1956-10-04T00:00:00');
    }

    public function testNavPlaceAndFeatureBuilders(): void
    {
        $place = NavPlace::point(51.4816, -3.1791, ['en' => ['Cardiff']])
            ->setId('https://example.org/place/1');

        $array = $place->toArray();
        self::assertSame('https://example.org/place/1', $array['id']);
        self::assertSame('FeatureCollection', $array['type']);
        self::assertCount(1, $array['features']);
        self::assertSame('Point', $array['features'][0]['geometry']['type']);
        self::assertSame([-3.1791, 51.4816], $array['features'][0]['geometry']['coordinates']);
        self::assertSame(['label' => ['en' => ['Cardiff']]], $array['features'][0]['properties']);

        $poly = NavPlace::polygon([[-3.2, 51.4], [-3.1, 51.4], [-3.1, 51.5], [-3.2, 51.4]]);
        self::assertSame('Polygon', $poly->getFeatures()[0]->getGeometryType());
        self::assertNull($poly->toArray()['features'][0]['properties']);

        $line = Feature::geometry('LineString', [[-3.2, 51.4], [-3.1, 51.5]])->setId('https://example.org/f/1');
        self::assertSame('Feature', $line->getType());
        self::assertSame('https://example.org/f/1', $line->getId());
    }

    public function testFeatureRejectsOutOfBoundsCoordinates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Feature::point(91.0, 0.0);
    }

    public function testFeatureRejectsPolygonWithTooFewPoints(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Feature::polygon([[0.0, 0.0], [1.0, 1.0]]);
    }

    public function testFeatureRejectsUnknownGeometryType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Feature::geometry('Circle', [0, 0]);
    }

    public function testRightsAllowedNamespacesAndExtensions(): void
    {
        self::assertTrue(Rights::isAllowed('https://creativecommons.org/licenses/by/4.0/'));
        self::assertTrue(Rights::isAllowed('http://creativecommons.org/publicdomain/mark/1.0/'));
        self::assertTrue(Rights::isAllowed('https://rightsstatements.org/vocab/InC/1.0/'));
        self::assertFalse(Rights::isAllowed('https://creativecommons.org/licenses/'));
        self::assertFalse(Rights::isAllowed('https://example.org/licences/custom'));

        self::assertSame('https://creativecommons.org/licenses/by/4.0/', (string) Rights::uri('https://creativecommons.org/licenses/by/4.0/'));

        Rights::allowNamespace('https://example.org/licences/');
        self::assertTrue(Rights::isAllowed('http://example.org/licences/custom'));

        Rights::resetNamespaces();
        self::assertFalse(Rights::isAllowed('http://example.org/licences/custom'));

        $this->expectException(InvalidArgumentException::class);
        Rights::uri('https://example.org/licences/custom');
    }

    public function testRequiredStatementAppendValueAndMetadataEntryAndEnums(): void
    {
        $rs = RequiredStatement::create(['en' => ['Attribution'], 'cy' => ['Priodoliad']], ['en' => ['Library'], 'cy' => ['Llyfrgell']]);

        $withNeutral = $rs->appendValue('(CC BY 4.0)');
        self::assertSame(['Library (CC BY 4.0)'], $withNeutral->getValue()->get('en'));
        self::assertSame(['Llyfrgell (CC BY 4.0)'], $withNeutral->getValue()->get('cy'));

        $withLang = $rs->appendValue(['en' => ['All rights reserved'], 'fr' => ['Bibliothèque']], ' — ');
        self::assertSame(['Library — All rights reserved'], $withLang->getValue()->get('en'));
        self::assertSame(['Llyfrgell'], $withLang->getValue()->get('cy'));
        self::assertSame(['Bibliothèque'], $withLang->getValue()->get('fr'));

        $entry = MetadataEntry::create('Date', '1920');
        self::assertSame('Date', $entry->getLabel()->first('none'));
        self::assertSame('1920', $entry->getValue()->first('none'));

        self::assertSame('paged', Behavior::Paged->value);
        self::assertSame('thumbnail-nav', Behavior::ThumbnailNav->value);
        self::assertSame('right-to-left', ViewingDirection::RightToLeft->value);
    }
}
