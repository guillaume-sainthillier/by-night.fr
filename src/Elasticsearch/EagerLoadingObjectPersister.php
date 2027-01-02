<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Elasticsearch;

use App\Contracts\MultipleEagerLoaderInterface;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;

/**
 * Loads the associations a document serializes for a whole batch of entities at once, before it is indexed: by
 * FOSElastica's async listener handler and by a populate's pages alike. Left to Doctrine, each entity would load
 * them one query at a time.
 */
final readonly class EagerLoadingObjectPersister implements ObjectPersisterInterface
{
    public function __construct(
        private ObjectPersisterInterface $decorated,
        /** @var class-string */
        private string $entityClass,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function handlesObject(object $object): bool
    {
        return $this->decorated->handlesObject($object);
    }

    public function insertOne(object $object): void
    {
        $this->insertMany([$object]);
    }

    public function replaceOne(object $object): void
    {
        $this->replaceMany([$object]);
    }

    public function deleteOne(object $object): void
    {
        $this->decorated->deleteOne($object);
    }

    public function deleteById(string $id, string|bool $routing = false): void
    {
        $this->decorated->deleteById($id, $routing);
    }

    public function insertMany(array $objects): void
    {
        $this->eagerLoad($objects);
        $this->decorated->insertMany($objects);
    }

    public function replaceMany(array $objects): void
    {
        $this->eagerLoad($objects);
        // An upsert: the document is merged into the stored one, and created when it is missing.
        // The indexes serialize null values (fos_elastica.yaml) so that a field which became null
        // is sent as null and clears what was stored, instead of being left out of the update.
        $this->decorated->replaceMany($objects);
    }

    public function deleteMany(array $objects): void
    {
        $this->decorated->deleteMany($objects);
    }

    public function deleteManyByIdentifiers(array $identifiers, string|bool $routing = false): void
    {
        $this->decorated->deleteManyByIdentifiers($identifiers, $routing);
    }

    /**
     * @param object[] $entities
     */
    private function eagerLoad(array $entities): void
    {
        if ([] === $entities) {
            return;
        }

        $repository = $this->entityManager->getRepository($this->entityClass);
        if ($repository instanceof MultipleEagerLoaderInterface) {
            $repository->loadAllEager(array_values($entities), ['view' => 'elasticsearch:document']);
        }
    }
}
