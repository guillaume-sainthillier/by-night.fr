<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Manager;

use App\Entity\Comment;
use App\Entity\Event;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The comments members write on an event's page, and their replies to a comment.
 */
final readonly class CommentManager
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * A member's new comment on an event, for its form: saved by publish().
     */
    public function create(User $user, Event $event): Comment
    {
        return new Comment()
            ->setUser($user)
            ->setEvent($event);
    }

    /**
     * A member's new reply to a comment, on the same event: saved by publish().
     */
    public function createReply(User $user, Comment $comment): Comment
    {
        $event = $comment->getEvent();
        \assert($event instanceof Event);

        return $this->create($user, $event)->setParent($comment);
    }

    /**
     * Saves a comment or a reply the member wrote. Flushes.
     */
    public function publish(Comment $comment): void
    {
        $comment->getParent()?->addChild($comment);
        $this->entityManager->persist($comment);
        $this->entityManager->flush();
    }
}
