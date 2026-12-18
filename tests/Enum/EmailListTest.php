<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Enum;

use App\Entity\User;
use App\Enum\EmailList;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailListTest extends TestCase
{
    #[DataProvider('lists')]
    public function testASubscribedMemberWhoseAddressReachesThemGetsTheList(EmailList $list): void
    {
        self::assertTrue($list->canSendTo($this->member()));
    }

    #[DataProvider('lists')]
    public function testAMemberWhoTurnedTheListOffDoesNotGetIt(EmailList $list): void
    {
        $member = $this->member();
        $list->unsubscribe($member);

        self::assertFalse($list->canSendTo($member));
    }

    #[DataProvider('lists')]
    public function testADisabledMemberDoesNotGetTheList(EmailList $list): void
    {
        self::assertFalse($list->canSendTo($this->member()->setEnabled(false)));
    }

    #[DataProvider('lists')]
    public function testAMemberWhoseAddressWouldNotReachThemDoesNotGetTheList(EmailList $list): void
    {
        self::assertFalse($list->canSendTo($this->member()->setLastLogin(new DateTimeImmutable('2017-06-01'))));
    }

    /**
     * @return iterable<string, array{EmailList}>
     */
    public static function lists(): iterable
    {
        foreach (EmailList::cases() as $list) {
            yield $list->value => [$list];
        }
    }

    private function member(): User
    {
        return new User()
            ->setEmail('member@example.com')
            ->setEnabled(true)
            ->setLastLogin(new DateTimeImmutable('2026-01-01'))
            ->setWeekendDigest(true)
            ->setFollowAlerts(true)
            ->setOutingAlerts(true)
            ->setPublisherNews(true);
    }
}
