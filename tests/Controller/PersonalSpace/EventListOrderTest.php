<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller\PersonalSpace;

use App\Entity\User;
use App\Enum\EventListSort;
use App\Enum\SortOrder;
use App\Factory\EventFactory;
use App\Factory\PublisherFactory;
use App\Factory\UserFactory;
use App\Tests\AppWebTestCase;
use DateTimeImmutable;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The order of an organizer's list of events: a column header clicked, or the one its publisher keeps.
 */
final class EventListOrderTest extends AppWebTestCase
{
    public function testTheListShowsTheEventsCreatedLastFirst(): void
    {
        $client = self::createClient();
        $user = $this->memberWithEvents();
        $client->loginUser($user);

        // An unknown sort (an old link, a hand-edited URL) is the list's own order
        foreach ([[], ['sort' => 'unknown']] as $query) {
            $crawler = $client->request('GET', self::organizerPath($user), $query);

            self::assertResponseIsSuccessful();
            self::assertSame(['Bal', 'Concert', 'Atelier'], $this->names($crawler));
        }
    }

    public function testAColumnHeaderSortsTheListOnItThenTheOtherWayRound(): void
    {
        $client = self::createClient();
        $user = $this->memberWithEvents();
        $client->loginUser($user);

        $crawler = $client->request('GET', self::organizerPath($user), ['q' => 'a', 'page' => 1]);
        $link = $crawler->filter('thead th a.table-sort')->reduce(static fn (Crawler $a) => 'Date' === $a->text());
        // In the calendar's order first, the search kept, from the first page
        self::assertSame(self::organizerPath($user) . '?q=a&sort=date&direction=asc', $link->attr('href'));

        $crawler = $client->click($link->link());

        self::assertSame(['Atelier', 'Concert', 'Bal'], $this->names($crawler));
        $header = $crawler->filter('thead th[aria-sort="ascending"]');
        self::assertSame('Date', $header->text());
        self::assertSame(self::organizerPath($user) . '?q=a&sort=date&direction=desc', $header->filter('a')->attr('href'));
        // The search keeps the order
        self::assertSame('date', $crawler->filter('#event-filters input[name="sort"]')->attr('value'));

        $crawler = $client->click($header->filter('a')->link());

        self::assertSame(['Bal', 'Concert', 'Atelier'], $this->names($crawler));
        self::assertSame('Date', $crawler->filter('thead th[aria-sort="descending"]')->text());
    }

    public function testAnEventSortsByName(): void
    {
        $client = self::createClient();
        $user = $this->memberWithEvents();
        $client->loginUser($user);

        $crawler = $client->request('GET', self::organizerPath($user), ['sort' => 'name']);

        self::assertSame(['Atelier', 'Bal', 'Concert'], $this->names($crawler));
    }

    public function testThePublisherKeepsTheOrderOfItsList(): void
    {
        $client = self::createClient();
        $user = $this->memberWithEvents();
        $client->loginUser($user);

        $crawler = $client->request('GET', self::organizerPath($user), ['sort' => 'date', 'status' => 'visible']);
        $client->submit($crawler->selectButton('Toujours lister dans cet ordre')->form());

        self::assertResponseRedirects(self::organizerPath($user) . '?status=visible');
        $publisher = PublisherFactory::find(['owner' => $user]);
        self::assertSame(EventListSort::Date, $publisher->getEventListSort());
        self::assertSame(SortOrder::Asc, $publisher->getEventListSortOrder());

        $crawler = $client->request('GET', self::organizerPath($user));

        self::assertSame(['Atelier', 'Concert', 'Bal'], $this->names($crawler));
        self::assertCount(0, $crawler->selectButton('Toujours lister dans cet ordre'));

        $client->submit($crawler->selectButton("Revenir à l'ordre de création")->form());

        self::assertNull(PublisherFactory::find(['owner' => $user])->getEventListSort());
        self::assertSame(['Bal', 'Concert', 'Atelier'], $this->names($client->request('GET', self::organizerPath($user))));
    }

    public function testTheOrderIsNotKeptWithoutTheTokenOfItsPage(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $client->request('POST', self::organizerPath($user, 'evenements/ordre'), ['sort' => 'date']);

        // Symfony 8.2 answers a failed #[IsCsrfTokenValid] with a 403, no longer with the login page
        self::assertResponseStatusCodeSame(403);
        self::assertNull(PublisherFactory::find(['owner' => $user])->getEventListSort());
    }

    /**
     * Three events created in an order that is neither their names' nor their dates'.
     */
    private function memberWithEvents(): User
    {
        $user = UserFactory::createOne();
        foreach (['Atelier' => '+1 day', 'Concert' => '+1 week', 'Bal' => '+1 month'] as $name => $date) {
            $day = new DateTimeImmutable($date);
            EventFactory::createOne(['user' => $user, 'name' => $name, 'startDate' => $day, 'endDate' => $day]);
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();

        return $crawler->filter('tbody tr > td:nth-child(2) a')->each(static fn (Crawler $link) => $link->text());
    }
}
