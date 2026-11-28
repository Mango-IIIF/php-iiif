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
 */
final class CollectionMapper
{
    private readonly ResourceMapping $fields;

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
        $this->fields->resetIssues();
        $result = Collection::create($this->ids->collection($this->fields->itemId($collection)));
        $this->fields->describe($result, $collection);
        $memberField = $this->config->fields()['members'] ?? null;

        if ($memberField === null) {
            foreach ($members as $member) {
                $result->addItem($this->mapMember($member));
            }

            return $result;
        }

        $byId = [];
        foreach ($members as $member) {
            $byId[$this->members->itemId($member)] = $member;
        }
        foreach (FieldReader::values($collection, $memberField, 'target_id', 'value') as $id) {
            $member = $byId[(string) $id] ?? null;
            if ($member !== null) {
                $result->addItem($this->mapMember($member));
            }
        }

        return $result;
    }

    /** @param Entity $entity */
    public function mapMember(array $entity): ManifestReference
    {
        return $this->members->mapReference($entity);
    }

    /**
     * Warnings for the collection's own mapped fields. Member warnings come from ManifestMapper.
     *
     * @return list<Violation>
     */
    public function issues(): array
    {
        return $this->fields->issues();
    }
}
