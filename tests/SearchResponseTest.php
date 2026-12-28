<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Tests;

use Pcw\Iiif\Presentation\Annotation\Body\TextualBody;
use Pcw\Iiif\Presentation\Annotation\Motivation;
use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Annotation;
use Pcw\Iiif\Presentation\Search\SearchResponse;
use Pcw\Iiif\Presentation\Serializer\V3\Serializer;
use PHPUnit\Framework\TestCase;

final class SearchResponseTest extends TestCase
{
    public function testEmptySearchResponseSerializesValidSearch2AnnotationPage(): void
    {
        $response = SearchResponse::create('https://example.org/manifest/1/search?q=dragon');

        self::assertTrue($response->isEmpty());
        self::assertSame('https://example.org/manifest/1/search?q=dragon', $response->getId());
        self::assertSame([], $response->getResults());
        self::assertSame([], $response->getMatches());
        self::assertNull($response->getTotal());
        self::assertNull($response->getStartIndex());
        self::assertNull($response->getCollectionId());
        self::assertNull($response->getFirst());
        self::assertNull($response->getLast());
        self::assertNull($response->getNext());
        self::assertNull($response->getPrev());

        $data = (new Serializer())->normalize($response);
        self::assertSame(SearchResponse::CONTEXT, $data['@context']);
        self::assertSame('https://example.org/manifest/1/search?q=dragon', $data['id']);
        self::assertSame('AnnotationPage', $data['type']);
        self::assertSame([], $data['items']);
        self::assertArrayNotHasKey('annotations', $data);
        self::assertArrayNotHasKey('partOf', $data);
    }

    public function testResultsMatchesAndPagingSerializeCorrectly(): void
    {
        $a1 = Annotation::create('https://example.org/manifest/1/annotation/1', 'https://example.org/manifest/1/canvas/1', Motivation::Supplementing)
            ->setBody(TextualBody::create('The red dragon flew over Cardiff.'));
        $a2 = Annotation::create('https://example.org/manifest/1/annotation/2', 'https://example.org/manifest/1/canvas/2', Motivation::Commenting)
            ->setBody(TextualBody::create('Another dragon sighting in Wales.'));

        $response = SearchResponse::create('https://example.org/manifest/1/search?q=dragon&page=1')
            ->setPaging(
                total: 25,
                pageSize: 10,
                page: 1,
                pageUrl: static fn (int $p): string => "https://example.org/manifest/1/search?q=dragon&page={$p}",
            )
            ->addResult($a1, TextQuoteSelector::create('dragon', 'The red ', ' flew'))
            ->addResult($a2, [
                TextQuoteSelector::create('dragon', 'Another ', ' sighting'),
                TextQuoteSelector::create('Wales', 'in ', '.'),
            ]);

        self::assertFalse($response->isEmpty());
        self::assertCount(2, $response->getResults());
        self::assertCount(2, $response->getMatches());
        self::assertSame(25, $response->getTotal());
        self::assertSame(10, $response->getStartIndex());
        self::assertSame('https://example.org/manifest/1/search?q=dragon', $response->getCollectionId());
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=0', $response->getFirst());
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=2', $response->getLast());
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=0', $response->getPrev());
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=2', $response->getNext());

        $data = (new Serializer())->normalize($response);
        self::assertSame(SearchResponse::CONTEXT, $data['@context']);
        self::assertSame(10, $data['startIndex']);
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=0', $data['prev']['id']);
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=2', $data['next']['id']);
        self::assertSame('https://example.org/manifest/1/search?q=dragon', $data['partOf']['id']);
        self::assertSame('AnnotationCollection', $data['partOf']['type']);
        self::assertSame(25, $data['partOf']['total']);
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=0', $data['partOf']['first']['id']);
        self::assertSame('https://example.org/manifest/1/search?q=dragon&page=2', $data['partOf']['last']['id']);

        self::assertCount(2, $data['items']);
        self::assertCount(1, $data['annotations']);
        self::assertCount(2, $data['annotations'][0]['items']);
        self::assertSame('contextualizing', $data['annotations'][0]['items'][0]['motivation']);
        self::assertCount(1, $data['annotations'][0]['items'][0]['target']['selector']);
        self::assertSame('TextQuoteSelector', $data['annotations'][0]['items'][0]['target']['selector'][0]['type']);
        self::assertCount(2, $data['annotations'][0]['items'][1]['target']['selector']);
    }

    public function testPagingBoundaryPagesAndCustomCollectionUrl(): void
    {
        $firstPage = SearchResponse::create('https://example.org/search?page=0')
            ->setPaging(5, 10, 0, static fn (int $p): string => "https://example.org/search?page={$p}", 'https://example.org/search/all');

        self::assertSame('https://example.org/search/all', $firstPage->getCollectionId());
        self::assertNull($firstPage->getPrev());
        self::assertNull($firstPage->getNext());
        self::assertSame('https://example.org/search?page=0', $firstPage->getFirst());
        self::assertSame('https://example.org/search?page=0', $firstPage->getLast());

        $bareUrl = SearchResponse::create('https://example.org/search')
            ->setPaging(0, 10, 0, static fn (int $p): string => "https://example.org/search?page={$p}");
        self::assertSame('https://example.org/search', $bareUrl->getCollectionId());
    }

    public function testEmptyRequestUrlThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SearchResponse::create('');
    }

    public function testInvalidPagingArgumentsThrow(): void
    {
        $response = SearchResponse::create('https://example.org/search');
        $this->expectException(InvalidArgumentException::class);
        $response->setPaging(10, 0, 0, static fn (int $p): string => "https://example.org/search?page={$p}");
    }
}
