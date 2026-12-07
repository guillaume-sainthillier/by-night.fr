<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Command;

use App\Entity\Event;
use App\Factory\EventFactory;
use App\Factory\EventTimesheetFactory;
use App\Import\SessionHorizon;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The sessions stored past their event's horizon go, as the imports now drop them, and the event ends with its last
 * session left.
 */
final class EventsDropFarSessionsCommandTest extends AppKernelTestCase
{
    public function testTheSessionsPastTheHorizonGo(): void
    {
        $horizon = (int) date('Y') + SessionHorizon::YEARS;
        $until2100 = $this->eventWithSessions([date('Y-m-d'), $horizon . '-12-31', ($horizon + 1) . '-01-07', '2100-12-30']);
        $later = $this->eventWithSessions([($horizon + 2) . '-06-01', ($horizon + 5) . '-12-31']);
        $within = $this->eventWithSessions([date('Y-m-d'), $horizon . '-06-01']);

        $display = $this->doRunCommand(['--apply' => true])->getDisplay();

        self::assertStringContainsString('2 session(s) dropped, 1 event(s)', $display);
        self::assertSame($horizon . '-12-31', EventFactory::find(['id' => $until2100->getId()])->getEndDate()?->format('Y-m-d'));
        self::assertSame(2, EventTimesheetFactory::count(['event' => $until2100]));
        self::assertSame(2, EventTimesheetFactory::count(['event' => $later]), 'Three years from its first session');
        self::assertSame(2, EventTimesheetFactory::count(['event' => $within]));
    }

    public function testPreviewWritesNothing(): void
    {
        $event = $this->eventWithSessions([date('Y-m-d'), '2100-12-30']);

        $display = $this->doRunCommand([])->getDisplay();

        self::assertStringContainsString('1 session(s) of 1 event(s) past their horizon', $display);
        self::assertSame(2, EventTimesheetFactory::count(['event' => $event]));
    }

    /**
     * @param list<string> $sessions
     */
    private function eventWithSessions(array $sessions): Event
    {
        $event = EventFactory::createOne(['startDate' => new DateTimeImmutable($sessions[0]), 'endDate' => new DateTimeImmutable(end($sessions))]);
        foreach ($sessions as $day) {
            EventTimesheetFactory::createOne(['event' => $event, 'startAt' => new DateTimeImmutable($day), 'endAt' => new DateTimeImmutable($day)]);
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function doRunCommand(array $input): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:events:drop-far-sessions'));
        $tester->execute($input);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        return $tester;
    }
}
