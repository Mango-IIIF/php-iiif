<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Search;

use Pcw\Iiif\Presentation\Annotation\Selector\TextQuoteSelector;
use Pcw\Iiif\Presentation\Exception\InvalidArgumentException;
use Pcw\Iiif\Presentation\Model\Annotation;

/**
 * A IIIF Content Search API 2.0 response: one page of the annotations that match a query, with
 * where each match falls in the annotation's text, and paging. The search itself (SQL, Solr,
 * Search API…) is the site's; this formats the answer. Serialise it with Serializer.
 *
 * An empty response, with no results, is still a valid answer.
 */
final class SearchResponse
{
    /** The Content Search 2.0 context, used instead of the Presentation context. */
    public const CONTEXT = 'http://iiif.io/api/search/2/context.json';

    /** @var list<Annotation> */
    private array $results = [];
    /** @var list<array{id: string, source: string, selectors: list<TextQuoteSelector>}> */
    private array $matches = [];
    /** @var array{total: int, pageSize: int, page: int, pageUrl: \Closure(int): string, collection: string}|null */
    private ?array $paging = null;

    private function __construct(private readonly string $id)
    {
    }

    /**
     * @param string $requestUrl the URL this response answers, which is its id
     */
    public static function create(string $requestUrl): self
    {
        if ($requestUrl === '') {
            throw new InvalidArgumentException('A search response needs the URL it answers');
        }

        return new self($requestUrl);
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Pages of results. $page is numbered from 0, and $pageUrl(int $n) gives page $n's URL. The
     * collection of all pages is $collectionUrl, by default this response's URL without its "page"
     * parameter.
     *
     * @param callable(int): string $pageUrl
     */
    public function setPaging(int $total, int $pageSize, int $page, callable $pageUrl, ?string $collectionUrl = null): self
    {
        if ($total < 0 || $pageSize < 1 || $page < 0) {
            throw new InvalidArgumentException('Paging needs a total of 0 or more, a page size of 1 or more and a page of 0 or more');
        }
        $this->paging = [
            'total' => $total,
            'pageSize' => $pageSize,
            'page' => $page,
            'pageUrl' => $pageUrl(...),
            'collection' => $collectionUrl ?? self::withoutPage($this->id),
        ];

        return $this;
    }

    /**
     * Adds a matching annotation and, optionally, where the query matched its text. Each match
     * becomes a "contextualizing" annotation that targets the result.
     *
     * @param TextQuoteSelector|list<TextQuoteSelector>|null $match
     */
    public function addResult(Annotation $annotation, TextQuoteSelector|array|null $match = null): self
    {
        $this->results[] = $annotation;
        $selectors = $match === null ? [] : (is_array($match) ? $match : [$match]);
        if ($selectors !== []) {
            $this->matches[] = ['id' => $this->id . '#match-' . (count($this->matches) + 1), 'source' => $annotation->getId(), 'selectors' => $selectors];
        }

        return $this;
    }

    /** @return list<Annotation> */
    public function getResults(): array
    {
        return $this->results;
    }

    /** @return list<array{id: string, source: string, selectors: list<TextQuoteSelector>}> */
    public function getMatches(): array
    {
        return $this->matches;
    }

    public function isEmpty(): bool
    {
        return $this->results === [];
    }

    public function getTotal(): ?int
    {
        return $this->paging['total'] ?? null;
    }

    /** The index of this page's first result in the whole result set, or null without paging. */
    public function getStartIndex(): ?int
    {
        return $this->paging === null ? null : $this->paging['page'] * $this->paging['pageSize'];
    }

    public function getCollectionId(): ?string
    {
        return $this->paging['collection'] ?? null;
    }

    public function getFirst(): ?string
    {
        return $this->pageUrl(0);
    }

    public function getLast(): ?string
    {
        return $this->pageUrl($this->lastPage());
    }

    /** The next page's URL, or null on the last page. */
    public function getNext(): ?string
    {
        return $this->paging === null || $this->paging['page'] >= $this->lastPage() ? null : $this->pageUrl($this->paging['page'] + 1);
    }

    /** The previous page's URL, or null on the first page. */
    public function getPrev(): ?string
    {
        return $this->paging === null || $this->paging['page'] === 0 ? null : $this->pageUrl($this->paging['page'] - 1);
    }

    private function lastPage(): int
    {
        return $this->paging === null ? 0 : max(0, intdiv($this->paging['total'] + $this->paging['pageSize'] - 1, $this->paging['pageSize']) - 1);
    }

    private function pageUrl(int $page): ?string
    {
        return $this->paging === null ? null : ($this->paging['pageUrl'])($page);
    }

    private static function withoutPage(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return $url;
        }
        parse_str($query, $parameters);
        unset($parameters['page']);
        $base = substr($url, 0, (int) strpos($url, '?'));

        return $parameters === [] ? $base : $base . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
