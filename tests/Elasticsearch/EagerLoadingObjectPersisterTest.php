<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Elasticsearch;

use App\Elasticsearch\EagerLoadingObjectPersister;
use App\Entity\Event;
use App\Factory\EventFactory;
use App\Tests\AppKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Elastica\Bulk;
use Elastica\Bulk\Action;
use Elastica\Client;
use Elastica\Document;
use FOS\ElasticaBundle\Persister\ObjectPersisterInterface;

final class EagerLoadingObjectPersisterTest extends AppKernelTestCase
{
    /**
     * The two async consumers can update the same document at once (BY-NIGHTFR-4VD).
     */
    public function testAConflictingUpdateIsRetried(): void
    {
        $client = self::getContainer()->get(\FOS\ElasticaBundle\Elastica\Client::class);
        self::assertInstanceOf(Client::class, $client);

        $bulk = new Bulk($client)->addDocument(new Document('1', ['name' => 'Concert']), Action::OP_TYPE_UPDATE);

        self::assertSame(3, $bulk->getActions()[0]->getMetadata()['retry_on_conflict'] ?? null);
    }

    public function testEveryIndexPersisterLoadsItsBatchesEagerly(): void
    {
        $registry = self::getContainer()->get('fos_elastica.persister_registry');

        foreach (['event', 'city', 'place', 'user', 'tag'] as $index) {
            self::assertInstanceOf(EagerLoadingObjectPersister::class, $registry->getPersister($index), $index);
        }
    }

    public function testAnUpdatedEventIsUpsertedWithItsVenueLoaded(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $id = EventFactory::createOne()->getId();
        $entityManager->clear();
        $event = $entityManager->find(Event::class, $id);
        self::assertNotNull($event);
        $place = $event->getPlace();
        self::assertNotNull($place);
        self::assertTrue($entityManager->getUnitOfWork()->isUninitializedObject($place));

        $decorated = $this->createMock(ObjectPersisterInterface::class);
        // An upsert, so a document missing from the index is created rather than rejected.
        // The fields that became null are not left behind: the index serializes them as null
        // (serialize_null in fos_elastica.yaml), and the merge clears what was stored.
        $decorated->expects(self::once())->method('replaceMany')->with([$event]);
        $decorated->expects(self::never())->method('replaceOne');

        new EagerLoadingObjectPersister($decorated, Event::class, $entityManager)->replaceOne($event);

        self::assertFalse($entityManager->getUnitOfWork()->isUninitializedObject($place));
    }
}
