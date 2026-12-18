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
use App\Entity\UserEvent;
use App\Manager\EventParticipationManager;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;

/**
 * Recounts the participations and interests of the events whose calendars are changed, by a member's "J'y vais", the
 * deletion of their account or the back office, once flushed (EventParticipationManager).
 *
 * @extends AbstractRecountListener<UserEvent, Event>
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class UserEventCountListener extends AbstractRecountListener
{
    public function __construct(private readonly EventParticipationManager $eventParticipationManager)
    {
    }

    protected function getChildClass(): string
    {
        return UserEvent::class;
    }

    protected function getParentClass(): string
    {
        return Event::class;
    }

    protected function getParentField(): string
    {
        return 'event';
    }

    protected function getCountedFields(): array
    {
        return ['event', 'going', 'wish'];
    }

    protected function getParent(object $child): mixed
    {
        return $child->getEvent();
    }

    protected function recount(array $parents): void
    {
        $this->eventParticipationManager->recount($parents);
    }
}
