<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Doctrine\EventListener;

use App\Cdn\EventPageCache;
use App\Entity\PartnerOffer;
use App\Message\PurgeCdnCacheTags;
use App\Messenger\TransactionalMessageDispatcher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Purges from Cloudflare the event pages that show partner offers when one is added, changed or removed: they stay
 * cached a day or more (EventPageCache), the agenda pages only ten minutes. Pages that show none yet pick up a new
 * offer when they expire.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class PartnerOfferPurgeListener implements ResetInterface
{
    private bool $changed = false;

    public function __construct(
        private readonly TransactionalMessageDispatcher $messageDispatcher,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof PartnerOffer) {
                $this->changed = true;

                return;
            }
        }

        // Its cities and venues only: the offer row itself may not change
        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            if ($collection->getOwner() instanceof PartnerOffer) {
                $this->changed = true;

                return;
            }
        }
    }

    public function postFlush(): void
    {
        if (!$this->changed) {
            return;
        }

        $this->reset();
        $this->messageDispatcher->dispatch(new PurgeCdnCacheTags([EventPageCache::PARTNER_OFFERS_TAG]));
    }

    public function reset(): void
    {
        $this->changed = false;
    }
}
