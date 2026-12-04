<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Manager;

use App\Elasticsearch\Message\DeleteManyDocumentsByIdentifiers;
use App\Elasticsearch\Message\RefreshEventDocuments;
use App\Elasticsearch\Message\ReplaceManyDocuments;
use App\Entity\Event;
use App\Entity\Tag;
use App\Repository\TagRepository;
use App\Utils\TagName;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Elastica\Index;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Folds the spellings of a tag into one ("Concerts", "CONCERT..." into "Concert", the most used), and names every tag
 * as TagName::normalize() does ("hip hop" is "Hip hop"), as the imports and the members' forms now do for the new ones.
 *
 * Written by SQL in one transaction: the merged tags' events take the kept tag as category or theme, their pages
 * redirect to its (MergedTag), and the tags go. A rename through Doctrine would have every event of the tag re-indexed
 * (EventDocumentRefreshListener) for a change the search reads the same ("hip hop", "Hip hop"); only the events that
 * changed tag are, after the commit, with the tags' own documents.
 */
final readonly class TagMerger
{
    private const int CHUNK_SIZE = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TagRepository $tagRepository,
        private MessageBusInterface $messageBus,
        #[Autowire(service: 'fos_elastica.index.tag')]
        private Index $tagIndex,
    ) {
    }

    /**
     * What a merge would do, nothing written.
     */
    public function plan(): TagMergePlan
    {
        $connection = $this->entityManager->getConnection();
        $uses = [];
        foreach ($connection->fetchAllAssociative(\sprintf('SELECT category_id AS id, COUNT(*) AS n FROM %s WHERE category_id IS NOT NULL GROUP BY category_id', $connection->quoteSingleIdentifier('event'))) as $row) {
            $uses[(int) $row['id']] = (int) $row['n'];
        }

        foreach ($connection->fetchAllAssociative('SELECT tag_id AS id, COUNT(*) AS n FROM event_tag GROUP BY tag_id') as $row) {
            $uses[(int) $row['id']] = ($uses[(int) $row['id']] ?? 0) + (int) $row['n'];
        }

        /** @var array<string, list<array{id: int, name: string, slug: string, uses: int}>> $groups */
        $groups = [];
        $removals = [];
        foreach ($connection->fetchAllAssociative('SELECT id, name, slug FROM tag ORDER BY id') as $row) {
            $id = (int) $row['id'];
            $tag = ['id' => $id, 'name' => (string) $row['name'], 'slug' => (string) $row['slug'], 'uses' => $uses[$id] ?? 0];
            // "66", "2018", "-": no tag the imports would make now, and none to merge another into
            if (!TagName::isMeaningful($tag['name'])) {
                $removals[] = $tag;

                continue;
            }

            $groups[TagName::key($tag['name'])][] = $tag;
        }

        $merges = [];
        $renames = [];
        $keys = [];
        foreach ($groups as $key => $tags) {
            // The most used spelling stays, the oldest between equals
            usort($tags, static fn (array $a, array $b): int => [$b['uses'], $a['id']] <=> [$a['uses'], $b['id']]);
            $kept = array_shift($tags);
            if ([] !== $tags) {
                $merges[] = new TagMergeGroup($kept, $tags);
            }

            $name = TagName::normalize($kept['name']);
            if ('' !== $name && $name !== $kept['name']) {
                $renames[$kept['id']] = ['from' => $kept['name'], 'to' => $name];
            }

            $keys[$kept['id']] = mb_substr((string) $key, 0, 128);
        }

        return new TagMergePlan($merges, $renames, $keys, $removals);
    }

    /**
     * Writes the plan, then has the search index follow.
     */
    public function apply(TagMergePlan $plan): void
    {
        $mergedIds = $plan->mergedIds();
        $removedIds = array_column($plan->removals, 'id');
        $goneIds = [...$mergedIds, ...$removedIds];
        $eventIds = [] === $goneIds ? [] : $this->eventIdsOf($goneIds);

        $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($plan, $removedIds): void {
            foreach ($plan->merges as $group) {
                $this->merge($connection, $group);
            }

            if ([] !== $removedIds) {
                $this->remove($connection, $removedIds);
            }

            $now = new DateTimeImmutable()->format('Y-m-d H:i:s');
            foreach ($plan->renames as $id => $rename) {
                $connection->update('tag', ['name' => $rename['to'], 'slug' => $this->tagRepository->slugify($rename['to']), 'updated_at' => $now], ['id' => $id]);
            }

            foreach ($plan->keys as $id => $key) {
                $connection->update('tag', ['match_key' => $key], ['id' => $id]);
            }
        });

        // The documents now read: the events that changed or lost a tag, the tags gone and renamed
        foreach (array_chunk($eventIds, self::CHUNK_SIZE) as $chunk) {
            $this->messageBus->dispatch(new RefreshEventDocuments(eventIds: $chunk));
        }

        foreach (array_chunk($goneIds, self::CHUNK_SIZE) as $chunk) {
            $this->messageBus->dispatch(new DeleteManyDocumentsByIdentifiers($this->tagIndex->getName(), $chunk, false));
        }

        foreach (array_chunk(array_keys($plan->renames), self::CHUNK_SIZE) as $chunk) {
            $this->messageBus->dispatch(new ReplaceManyDocuments($this->tagIndex->getName(), Tag::class, $chunk));
        }

        // The rows were written behind Doctrine's back
        $this->entityManager->clear();
    }

    /**
     * The events lose these tags, as category or theme, and the tags go. Their pages answer 404: nothing leads there.
     *
     * @param list<int> $tagIds
     */
    private function remove(Connection $connection, array $tagIds): void
    {
        $types = ['tags' => ArrayParameterType::INTEGER];

        $this->entityManager->createQueryBuilder()
            ->update(Event::class, 'e')
            ->set('e.category', ':none')
            ->where('e.category IN (:tags)')
            ->setParameter('none', null)
            ->setParameter('tags', $tagIds)
            ->getQuery()
            ->execute();
        $connection->executeStatement('DELETE FROM event_tag WHERE tag_id IN (:tags)', ['tags' => $tagIds], $types);
        $connection->executeStatement('DELETE FROM merged_tag WHERE tag_id IN (:tags)', ['tags' => $tagIds], $types);
        $connection->executeStatement('DELETE FROM upcoming_category WHERE tag_id IN (:tags)', ['tags' => $tagIds], $types);
        $connection->executeStatement('DELETE FROM tag WHERE id IN (:tags)', ['tags' => $tagIds], $types);
    }

    private function merge(Connection $connection, TagMergeGroup $group): void
    {
        $keptId = $group->kept['id'];
        $mergedIds = array_column($group->merged, 'id');
        $types = ['merged' => ArrayParameterType::INTEGER];

        $this->entityManager->createQueryBuilder()
            ->update(Event::class, 'e')
            ->set('e.category', ':kept')
            ->where('e.category IN (:merged)')
            ->setParameter('kept', $keptId)
            ->setParameter('merged', $mergedIds)
            ->getQuery()
            ->execute();

        // The themes, once per event: an event may already have the kept tag among them
        $connection->executeStatement(
            'INSERT INTO event_tag (event_id, tag_id) SELECT DISTINCT et.event_id, :kept FROM event_tag et WHERE et.tag_id IN (:merged) AND NOT EXISTS (SELECT 1 FROM event_tag x WHERE x.event_id = et.event_id AND x.tag_id = :kept)',
            ['kept' => $keptId, 'merged' => $mergedIds],
            $types,
        );
        $connection->executeStatement('DELETE FROM event_tag WHERE tag_id IN (:merged)', ['merged' => $mergedIds], $types);

        // Tags merged before into one of these now lead to the kept one
        $connection->executeStatement('UPDATE merged_tag SET tag_id = :kept WHERE tag_id IN (:merged)', ['kept' => $keptId, 'merged' => $mergedIds], $types);
        foreach ($group->merged as $tag) {
            $connection->insert('merged_tag', ['former_id' => $tag['id'], 'former_slug' => $tag['slug'], 'tag_id' => $keptId]);
        }

        // Their counts of events to come go with them, the kept tag's are recounted at the next count
        $connection->executeStatement('DELETE FROM upcoming_category WHERE tag_id IN (:merged)', ['merged' => $mergedIds], $types);
        $connection->executeStatement('DELETE FROM tag WHERE id IN (:merged)', ['merged' => $mergedIds], $types);
    }

    /**
     * @param list<int> $tagIds
     *
     * @return list<int> the events whose category or one of whose themes is among these tags
     */
    private function eventIdsOf(array $tagIds): array
    {
        $connection = $this->entityManager->getConnection();
        $ids = [
            ...$connection->fetchFirstColumn(\sprintf('SELECT id FROM %s WHERE category_id IN (?)', $connection->quoteSingleIdentifier('event')), [$tagIds], [ArrayParameterType::INTEGER]),
            ...$connection->fetchFirstColumn('SELECT event_id FROM event_tag WHERE tag_id IN (?)', [$tagIds], [ArrayParameterType::INTEGER]),
        ];

        return array_values(array_unique(array_map(intval(...), $ids)));
    }
}
