<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller\PersonalSpace;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use App\Factory\CountryFactory;
use App\Factory\EventFactory;
use App\Factory\UserFactory;
use App\Tests\AppWebTestCase;
use DateTimeImmutable;
use Vich\UploaderBundle\Entity\File as EmbeddedFile;

/**
 * "Dupliquer": the new event form, filled in as one of the publisher's events.
 */
final class EventDuplicateTest extends AppWebTestCase
{
    public function testADuplicateIsANewEventOfTheSamePublisher(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $original = $this->original($user);
        $client->loginUser($user);

        $crawler = $client->request('GET', self::organizerPath($user));
        $crawler = $client->click($crawler->filter(\sprintf('a[href$="/evenements/create/%d"]', $original->getId()))->link());

        self::assertResponseIsSuccessful();
        // The create form, filled in with the copy
        self::assertSelectorTextSame('h1', 'Publier un événement');
        self::assertAnySelectorTextContains('.card', 'sera reprise. Choisissez-en une autre');
        $form = $crawler->filter('form[name="app_event"]')->form();
        self::assertSame('Soirée swing', $form['app_event[name]']->getValue());
        self::assertSame('Le Bikini', $form['app_event[place][name]']->getValue());
        self::assertSame('31520', $form['app_event[place][city][postalCode]']->getValue());
        // A copy of a cancelled event is not cancelled
        self::assertSame('', $form['app_event[status]']->getValue());

        $day = new DateTimeImmutable('+5 weeks')->format('Y-m-d');
        $form['app_event[dateRange][from]'] = $day;
        $form['app_event[dateRange][to]'] = $day;
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($user));
        $events = EventFactory::findBy(['name' => 'Soirée swing']);
        self::assertCount(2, $events);
        usort($events, static fn (Event $a, Event $b): int => $a->getId() <=> $b->getId());
        [$kept, $copy] = $events;
        self::assertSame($original->getId(), $kept->getId());
        self::assertSame(EventStatus::Cancelled, $kept->getStatus());
        self::assertSame($day, $copy->getStartDate()?->format('Y-m-d'));
        self::assertSame($original->getPublisher()?->getId(), $copy->getPublisher()?->getId());
        self::assertNull($copy->getStatus());
        self::assertNull($copy->getExternalReference());
        // Its picture is the original's, downloaded as an imported one's
        self::assertMatchesRegularExpression('#^https://data\.by-night\.test/uploads/documents/.+/poster\.jpg$#', (string) $copy->getUrl());
        self::assertNull($copy->getImage()->getName());
    }

    /**
     * Another publisher's event, even published, is not one the member may copy.
     */
    public function testTheEventOfAnotherPublisherCannotBeDuplicated(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $other = EventFactory::createOne();
        $client->loginUser($user);

        $client->request('GET', self::organizerPath($user, \sprintf('evenements/create/%d', $other->getId())));

        self::assertResponseStatusCodeSame(403);
    }

    public function testAMemberWhoCannotPublishCannotDuplicate(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => false]);
        $event = EventFactory::createOne(['user' => $user]);
        $client->loginUser($user);

        $client->request('GET', self::organizerPath($user, \sprintf('evenements/create/%d', $event->getId())));

        self::assertResponseStatusCodeSame(403);
    }

    private function original(User $user): Event
    {
        $image = new EmbeddedFile();
        $image->setName('poster.jpg');
        $day = new DateTimeImmutable('+1 week');

        return EventFactory::createOne([
            'user' => $user,
            'name' => 'Soirée swing',
            'description' => 'Une grande soirée de danse swing, avec initiation pour les débutants.',
            'startDate' => $day,
            'endDate' => $day,
            'placeName' => 'Le Bikini',
            'placeStreet' => 'Rue Théodore Monod',
            'placeCity' => 'Ramonville-Saint-Agne',
            'placePostalCode' => '31520',
            'placeCountry' => CountryFactory::find(['id' => 'FR']),
            'status' => EventStatus::Cancelled,
            'externalReference' => 'SWING-1',
            'image' => $image,
        ]);
    }
}
