<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Doctrine\EventListener;

use App\Entity\Comment;
use App\Entity\Event;
use App\Manager\CommentCountManager;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;

/**
 * Recounts the comments of the events whose comments are written, moderated or deleted (with their member), once
 * flushed (CommentCountManager).
 *
 * @extends AbstractRecountListener<Comment, Event>
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class CommentCountListener extends AbstractRecountListener
{
    public function __construct(private readonly CommentCountManager $commentCountManager)
    {
    }

    protected function getChildClass(): string
    {
        return Comment::class;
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
        return ['event', 'parent', 'approved'];
    }

    protected function getParent(object $child): mixed
    {
        return $child->getEvent();
    }

    protected function recount(array $parents): void
    {
        $this->commentCountManager->recount($parents);
    }
}
