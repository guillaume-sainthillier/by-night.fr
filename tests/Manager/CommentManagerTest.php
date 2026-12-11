<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Manager;

use App\Factory\CommentFactory;
use App\Factory\EventFactory;
use App\Factory\UserFactory;
use App\Manager\CommentManager;
use App\Tests\AppKernelTestCase;

use function Zenstruck\Foundry\Persistence\flush_after;

final class CommentManagerTest extends AppKernelTestCase
{
    public function testACommentIsTheMembersOnTheEvent(): void
    {
        $user = UserFactory::createOne();
        $event = EventFactory::createOne();

        $comment = $this->manager()->create($user, $event)->setComment('Qui vient ce soir ?');
        flush_after(fn () => $this->manager()->publish($comment));

        $saved = CommentFactory::find(['comment' => 'Qui vient ce soir ?']);
        self::assertSame($user->getId(), $saved->getUser()?->getId());
        self::assertSame($event->getId(), $saved->getEvent()?->getId());
        self::assertNull($saved->getParent());
    }

    public function testAReplyAnswersItsCommentOnTheSameEvent(): void
    {
        $comment = CommentFactory::createOne(['comment' => 'Qui vient ce soir ?']);
        $user = UserFactory::createOne();

        $reply = $this->manager()->createReply($user, $comment)->setComment('Moi, avec plaisir');
        flush_after(fn () => $this->manager()->publish($reply));

        $saved = CommentFactory::find(['comment' => 'Moi, avec plaisir']);
        self::assertSame($comment->getId(), $saved->getParent()?->getId());
        self::assertSame($comment->getEvent()?->getId(), $saved->getEvent()?->getId());
        self::assertTrue($comment->getChildren()->contains($reply));
    }

    private function manager(): CommentManager
    {
        return self::getContainer()->get(CommentManager::class);
    }
}
