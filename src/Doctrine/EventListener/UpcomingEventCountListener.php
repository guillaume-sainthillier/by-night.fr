<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Doctrine\EventListener;

use App\Entity\Event;
use App\Entity\Place;
use App\Message\RecountUpcomingEvents;
use App\Messenger\TransactionalMessageDispatcher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Recounts the events to come of the venues (and their cities and countries) whose events are created, changed or
 * deleted on the site, by a member in their personal space or by an admin in the back office, once the change is
 * committed: the nightly app:events:count-upcoming would only show them the next day.
 *
 * Imports are left to the nightly count: they run in workers and commands, outside any request, and change thousands
 * of events a day on venues the parser worker keeps writing.
 *
 * @extends AbstractRecountListener<Event, Place>
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class UpcomingEventCountListener extends AbstractRecountListener
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly TransactionalMessageDispatcher $messageDispatcher,
    ) {
    }

    protected function watches(): bool
    {
        return null !== $this->requestStack->getMainRequest();
    }

    protected function getChildClass(): string
    {
        return Event::class;
    }

    protected function getParentClass(): string
    {
        return Place::class;
    }

    protected function getParentField(): string
    {
        return 'place';
    }

    /**
     * What decides whether and where an event is counted (EventRepository::whereUpcoming() and its category).
     */
    protected function getCountedFields(): array
    {
        return ['place', 'draft', 'duplicateOf', 'endDate', 'sourceCategory'];
    }

    protected function getParent(object $child): mixed
    {
        return $child->getPlace();
    }

    protected function recount(array $parents): void
    {
        // Read now: a venue created in the same flush has no id yet in onFlush
        $placeIds = [];
        foreach ($parents as $place) {
            if (null !== $place->getId()) {
                $placeIds[$place->getId()] = true;
            }
        }

        if ([] !== $placeIds) {
            // Held until the commit when the flush is part of a transaction (DoctrineEventHandler::handleOne())
            $this->messageDispatcher->dispatch(new RecountUpcomingEvents(array_keys($placeIds)));
        }
    }
}
