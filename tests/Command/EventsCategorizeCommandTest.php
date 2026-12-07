<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Command;

use App\Elasticsearch\Message\RefreshEventDocuments;
use App\Enum\Category;
use App\Factory\EventFactory;
use App\Factory\TagFactory;
use App\Tests\AppKernelTestCase;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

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
        $toCome = EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['name' => 'Lorem ipsum', 'type' => null, 'sourceCategory' => $tag, 'themes' => [], 'fromData' => 'openagenda']);
        $over = EventFactory::new()->withDates(new DateTimeImmutable('-1 month'))->create(['name' => 'Lorem ipsum', 'type' => null, 'sourceCategory' => $tag, 'themes' => [], 'fromData' => 'openagenda']);
        save($tag->setCategory(Category::Concert));

        self::assertStringContainsString('1 event(s) changed category among those to come', $this->categorize([]));
        self::assertSame([Category::Concert, null], [refresh($toCome)->getCategory(), refresh($over)->getCategory()]);

        $this->categorize(['--all' => true]);
        self::assertSame(Category::Concert, refresh($over)->getCategory());
    }

    /**
     * An event no tag says anything of takes the category its name names; the documents of the events that changed are
     * refreshed, every categorized one's with --reindex.
     */
    public function testTheWordsNameTheCategoryOfTheOthersAndTheirDocumentsAreRefreshed(): void
    {
        $market = EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['name' => 'Grande brocante de printemps', 'type' => null, 'sourceCategory' => null, 'themes' => [], 'fromData' => 'openagenda']);
        save($market->setCategory(null));
        $concert = EventFactory::new()->withDates(new DateTimeImmutable('tomorrow'))->create(['name' => 'Lorem ipsum', 'type' => null, 'sourceCategory' => null, 'themes' => [], 'fromData' => 'openagenda']);
        save($concert->setCategory(Category::Concert));

        $this->categorize([]);

        self::assertSame(Category::Market, refresh($market)->getCategory());
        self::assertNull(refresh($concert)->getCategory(), 'Neither its tags nor its words say it is one');
        self::assertSame([[$market->getId(), $concert->getId()]], $this->refreshed());

        $this->transport()->reset();
        $this->categorize(['--reindex' => true]);
        self::assertSame([[$market->getId()]], $this->refreshed());
    }

    /**
     * @return list<list<int>> the events of each refresh asked
     */
    private function refreshed(): array
    {
        return array_map(static function (Envelope $envelope): array {
            $message = $envelope->getMessage();
            self::assertInstanceOf(RefreshEventDocuments::class, $message);

            return $message->eventIds;
        }, $this->transport()->getSent());
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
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
