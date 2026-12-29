<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Mapping;

use Pcw\Iiif\Presentation\Mapping\Resolver\MediaResolver;
use Pcw\Iiif\Presentation\Mapping\Resolver\TermResolver;
use Pcw\Iiif\Presentation\Model\Collection;
use Pcw\Iiif\Presentation\Model\ManifestReference;
use Pcw\Iiif\Presentation\Validation\Violation;

/**
 * Maps a collection entity and preloaded member entities to a Collection.
 *
 * @phpstan-import-type Entity from ResourceMapping
 * @phpstan-import-type Translations from ResourceMapping
 */
final class CollectionMapper
{
    private readonly ResourceMapping $fields;
    /** @var list<Violation> */
    private array $issues = [];

    public function __construct(
        private readonly PublishingIdStrategy $ids,
        private readonly MappingConfig $config,
        private readonly ManifestMapper $members,
        ?MediaResolver $media = null,
        ?TermResolver $terms = null,
    ) {
        $this->fields = new ResourceMapping($config, $media, $terms);
    }

    /**
     * @param Entity $collection
     * @param iterable<Entity> $members
     */
    public function map(array $collection, iterable $members): Collection
    {
        return $this->build($collection, [], $members, $this->members->itemId(...), $this->mapMember(...));
    }

    /**
     * @param Translations $collectionTranslations
     * @param iterable<Translations> $memberTranslations
     */
    public function mapTranslations(array $collectionTranslations, iterable $memberTranslations): Collection
    {
        return $this->build(
            $this->fields->primaryTranslation($collectionTranslations),
            $collectionTranslations,
            $memberTranslations,
            $this->members->itemIdFromTranslations(...),
            $this->mapMemberTranslations(...),
        );
    }

    /** @param Entity $entity */
    public function mapMember(array $entity): ManifestReference
    {
        return $this->members->mapReference($entity);
    }

    /** @param Translations $translations */
    public function mapMemberTranslations(array $translations): ManifestReference
    {
        return $this->members->mapReferenceTranslations($translations);
    }

    /**
     * Warnings for the collection's own mapped fields. Member warnings come from ManifestMapper.
     *
     * @return list<Violation>
     */
    public function issues(): array
    {
        return $this->issues;
    }

    /**
     * @template T
     *
     * @param Entity $collection
     * @param Translations $translations
     * @param iterable<T> $members
     * @param callable(T): string $idOf
     * @param callable(T): ManifestReference $mapMember
     */
    private function build(array $collection, array $translations, iterable $members, callable $idOf, callable $mapMember): Collection
    {
        /** @var list<Violation> $issues */
        $issues = [];
        try {
            $result = Collection::create($this->ids->collection($this->fields->itemId($collection)));
            $this->fields->describe($result, $collection, $translations, issues: $issues);
            $memberField = $this->config->fields()['members'] ?? null;

            if ($memberField === null) {
                foreach ($members as $member) {
                    $result->addItem($mapMember($member));
                }

                return $result;
            }

            $byId = [];
            foreach ($members as $member) {
                $byId[$idOf($member)] = $member;
            }
            foreach (FieldReader::values($collection, $memberField, 'target_id', 'value') as $id) {
                $member = $byId[(string) $id] ?? null;
                if ($member !== null) {
                    $result->addItem($mapMember($member));
                }
            }

            return $result;
        } finally {
            $this->issues = $issues;
        }
    }
}
