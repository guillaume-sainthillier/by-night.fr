<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Doctrine\EventListener;

use App\Cdn\EventPageCache;
use App\Factory\CityFactory;
use App\Factory\EventFactory;
use App\Factory\PartnerOfferFactory;
use App\Message\PurgeCdnCacheTags;
use App\Tests\AppKernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function Zenstruck\Foundry\Persistence\delete;
use function Zenstruck\Foundry\Persistence\save;

final class PartnerOfferPurgeListenerTest extends AppKernelTestCase
{
    public function testANewOfferPurgesThePagesShowingOffers(): void
    {
        PartnerOfferFactory::createOne(['cities' => [CityFactory::createOne()]]);

        self::assertSame([[EventPageCache::PARTNER_OFFERS_TAG]], $this->getPurgedTagLists());
    }

    public function testAnEditedOfferPurgesThem(): void
    {
        $offer = PartnerOfferFactory::createOne(['cities' => [CityFactory::createOne()]]);
        $this->getTransport()->reset();

        $offer->setPitch("Le plus grand aquarium d'Europe");
        save($offer);

        self::assertSame([[EventPageCache::PARTNER_OFFERS_TAG]], $this->getPurgedTagLists());
    }

    public function testAnOfferGivenAnotherCityPurgesThem(): void
    {
        $offer = PartnerOfferFactory::createOne(['cities' => [CityFactory::createOne()]]);
        $otherCity = CityFactory::createOne();
        $this->getTransport()->reset();

        // The offer row itself does not change
        $offer->addCity($otherCity);
        save($offer);

        self::assertSame([[EventPageCache::PARTNER_OFFERS_TAG]], $this->getPurgedTagLists());
    }

    public function testADeletedOfferPurgesThem(): void
    {
        $offer = PartnerOfferFactory::createOne(['cities' => [CityFactory::createOne()]]);
        $this->getTransport()->reset();

        delete($offer);

        self::assertSame([[EventPageCache::PARTNER_OFFERS_TAG]], $this->getPurgedTagLists());
    }

    public function testAnotherChangePurgesNoOfferPage(): void
    {
        EventFactory::createOne();

        self::assertNotContains([EventPageCache::PARTNER_OFFERS_TAG], $this->getPurgedTagLists());
    }

    /**
     * @return list<list<string>> the tags of each message
     *
     * @phpstan-impure
     */
    private function getPurgedTagLists(): array
    {
        $lists = [];
        foreach ($this->getTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(PurgeCdnCacheTags::class, $message);
            $lists[] = $message->tags;
        }

        return $lists;
    }

    private function getTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.cdn');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
