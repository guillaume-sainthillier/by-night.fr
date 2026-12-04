<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Command;

use App\Enum\Category;
use App\Factory\EventFactory;
use App\Factory\TagFactory;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Zenstruck\Foundry\Persistence\refresh;
use function Zenstruck\Foundry\Persistence\save;

/**
 * A tag mapped in the back office since its events were imported: the nightly pass gives them its category, those to
 * come by default, every one with --all.
 */
final class EventsCategorizeCommandTest extends AppKernelTestCase
{
    public function testTheEventsOfATagMappedSinceTakeItsCategory(): void
    {
        $tag = TagFactory::createOne(['name' => 'Concerts live']);
        $toCome = EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['sourceCategory' => $tag, 'themes' => [], 'fromData' => 'openagenda']);
        $over = EventFactory::new()->withDates(new DateTimeImmutable('-1 month'))->create(['sourceCategory' => $tag, 'themes' => [], 'fromData' => 'openagenda']);
        save($tag->setCategory(Category::Concert));

        self::assertStringContainsString('1 event(s) changed category among those to come', $this->categorize([]));
        self::assertSame([Category::Concert, null], [refresh($toCome)->getCategory(), refresh($over)->getCategory()]);

        $this->categorize(['--all' => true]);
        self::assertSame(Category::Concert, refresh($over)->getCategory());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function categorize(array $input): string
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:events:categorize'));
        $tester->execute($input);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        return $tester->getDisplay();
    }
}
