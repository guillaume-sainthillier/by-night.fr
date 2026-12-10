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
use App\Enum\Category;
use App\Enum\EventStatus;
use App\Factory\CommentFactory;
use App\Factory\CountryFactory;
use App\Factory\EventFactory;
use App\Factory\EventTimesheetFactory;
use App\Factory\PublisherFactory;
use App\Factory\TagFactory;
use App\Factory\UserEventFactory;
use App\Factory\UserFactory;
use App\Message\RecountUpcomingEvents;
use App\MessageHandler\RecountUpcomingEventsHandler;
use App\Picture\ImageFormats;
use App\SearchRepository\EventElasticaRepository;
use App\Tests\AppWebTestCase;
use ArrayObject;
use DateTimeImmutable;
use Elastica\Query;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use FOS\ElasticaBundle\Manager\RepositoryManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class EventControllerTest extends AppWebTestCase
{
    public function testTheDeleteButtonOfTheActionBarDeletesTheEvent(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        $eventId = $event->getId();
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $eventId));

        self::assertResponseIsSuccessful();
        // The button sits in the event form's action bar, its form attribute makes it submit the delete form
        $deleteButton = $crawler->filter('form[name="app_event"] .form-actions-fixed button[form="event-delete-form"]');
        self::assertCount(1, $deleteButton);

        $client->submit($deleteButton->form());

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        self::assertSame(0, EventFactory::count(['id' => $eventId]));
    }

    public function testTheDeleteFormOfTheListDeletesTheEvent(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        $eventId = $event->getId();
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser()));

        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter(\sprintf('form.form-delete-%d', $eventId))->form());

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        self::assertSame(0, EventFactory::count(['id' => $eventId]));
    }

    public function testTheListListensToTheMembersChannelForTheirJobs(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $crawler = $client->request('GET', self::organizerPath($user));

        self::assertResponseIsSuccessful();
        self::assertStringEndsWith(rawurlencode('https://by-night.test/users/' . $user->getId()), (string) $crawler->filter('[data-transfer-toasts]')->attr('data-transfer-toasts'));
        self::assertSame('__Secure-mercure_access_token', ($client->getResponse()->headers->getCookies()[0] ?? null)?->getName());
    }

    public function testTheStatusFilterKeepsTheEventsItsSwitchIsSetFor(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        EventFactory::createOne(['user' => $user, 'name' => 'En ligne']);
        EventFactory::createOne(['user' => $user, 'name' => 'Masqué', 'draft' => true]);
        EventFactory::createOne(['user' => $user, 'name' => 'Annulé', 'status' => EventStatus::Cancelled]);
        EventFactory::createOne(['name' => "L'événement d'un autre"]);
        $client->loginUser($user);

        // Newest first; an unknown status (an old link, a hand-edited URL) lists every event
        foreach ([
            '' => ['Annulé', 'Masqué', 'En ligne'],
            'visible' => ['Annulé', 'En ligne'],
            'hidden' => ['Masqué'],
            'cancelled' => ['Annulé'],
            'unknown' => ['Annulé', 'Masqué', 'En ligne'],
        ] as $status => $names) {
            $crawler = $client->request('GET', self::organizerPath($user), ['status' => $status]);

            self::assertResponseIsSuccessful();
            self::assertSame($names, $crawler->filter('tbody tr > td:nth-child(2) a')->each(static fn ($link) => $link->text()), $status);
        }
    }

    public function testTheStatusFilterCountsTheEventsOfEachStatus(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        EventFactory::createMany(2, ['user' => $user]);
        EventFactory::createOne(['user' => $user, 'draft' => true, 'status' => EventStatus::Cancelled]);
        EventFactory::createOne();
        $client->loginUser($user);

        // Counted whatever the search: the counts tell what each filter would list
        $crawler = $client->request('GET', self::organizerPath($user), ['q' => 'no match', 'status' => 'hidden']);

        self::assertResponseIsSuccessful();
        $counters = $crawler->filter('#event-counters a');
        self::assertSame(['Total créés 3', 'En ligne 2', 'Masqués 1', 'Annulés 1'], $counters->each(static fn ($counter) => $counter->text()));
        // Each counter keeps the search; the search form keeps the status
        self::assertSame(self::organizerPath($user) . '?q=no%20match&status=cancelled', $counters->last()->attr('href'));
        self::assertSame('Masqués 1', $crawler->filter('#event-counters a[aria-current="page"]')->text());
        self::assertSame('hidden', $crawler->filter('#event-filters input[name="status"]')->attr('value'));
        self::assertSelectorTextContains('.empty-title', 'Aucun événement ne correspond à votre recherche');
        self::assertSelectorExists('.empty-img img.illustration[src*="/illustrations/no-results."]');
    }

    public function testAMemberWithoutEventsLearnsHowToPublishOne(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $client->request('GET', self::organizerPath($user));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.empty-title', "Vous n'avez pas encore créé d'événement");
        self::assertSelectorExists('.empty-img img.illustration[src*="/illustrations/events."][loading="lazy"]');
    }

    public function testADeletionWithoutTheTokenOfItsPageIsRefused(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        $eventId = $event->getId();
        $client->loginUser($event->getUser());

        // What a form posted from another site would send
        $client->request('POST', self::organizerPath($event->getUser(), 'evenements/' . $eventId), ['_method' => 'DELETE']);

        // Symfony 8.2 answers a failed #[IsCsrfTokenValid] with a 403, no longer with the login page
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, EventFactory::count(['id' => $eventId]));
    }

    public function testEditingAnEventSavesIt(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['name' => 'Concert de jazz']);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[name]'] = 'Concert de jazz manouche';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        self::assertSame('Concert de jazz manouche', EventFactory::find(['id' => $event->getId()])->getName());
    }

    /**
     * The edit goes through a DTO that EventEntityFactory writes back field by field:
     * what the DTO leaves out is erased, although the form never showed it.
     */
    public function testEditingAnEventKeepsWhatTheFormDoesNotShow(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['name' => 'Concert de jazz', 'type' => 'Concert']);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[name]'] = 'Concert de jazz manouche';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        $saved = EventFactory::find(['id' => $event->getId()]);
        self::assertSame('Concert', $saved->getType());
    }

    public function testAStatusMessageIsSavedWithItsStatus(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[status]'] = EventStatus::Postponed->value;
        $form['app_event[statusMessage]'] = 'Reporté au 15 mars';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        $saved = EventFactory::find(['id' => $event->getId()]);
        self::assertSame(EventStatus::Postponed, $saved->getStatus());
        self::assertSame('Reporté au 15 mars', $saved->getStatusMessage());
    }

    /**
     * The form hides the message while the event is "Programmé", and the event page shows a message saved without a
     * status: one sent all the same (without JavaScript, or forged) is dropped.
     */
    public function testAStatusMessageWithoutStatusIsDropped(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['status' => EventStatus::Postponed, 'statusMessage' => 'Reporté au 15 mars']);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[status]'] = '';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        $saved = EventFactory::find(['id' => $event->getId()]);
        self::assertNull($saved->getStatus());
        self::assertNull($saved->getStatusMessage());
    }

    /**
     * The event used to be saved while the form was being submitted, before its validation:
     * a forged cross-site submission, without the token, edited the event all the same.
     */
    public function testAnEditWithoutTheTokenOfItsPageSavesNothing(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['name' => 'Concert de jazz']);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[name]'] = 'Forged name';
        $form['app_event[_token]'] = 'forged';
        $client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Concert de jazz', EventFactory::find(['id' => $event->getId()])->getName());
    }

    public function testAnEditTheFirewallRefusesSavesNothing(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['name' => 'Concert de jazz']);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[name]'] = 'Film Streaming gratuit';
        $client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Concert de jazz', EventFactory::find(['id' => $event->getId()])->getName());
    }

    public function testCreatingAnEventSavesIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $client->submit($this->newEventForm($client, 'Soirée swing au Bikini'));

        self::assertResponseRedirects(self::organizerPath($user));
        $event = EventFactory::find(['name' => 'Soirée swing au Bikini']);
        self::assertSame($user->getId(), $event->getUser()?->getId());
        self::assertFalse($event->isDraft());
    }

    /**
     * A member says what their event is from the categories' list.
     */
    public function testAMemberChoosesTheCategoryOfTheirEvent(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée swing au Bikini');
        $form['app_event[category]'] = 'danse';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($user));
        self::assertSame(Category::Dance, EventFactory::find(['name' => 'Soirée swing au Bikini'])->getCategory());
    }

    /**
     * The category a member typed before the list came, a tag, becomes one of their event's themes; left without a
     * category, the event is what that tag is mapped to.
     */
    public function testTheCategoryAMemberTypedBeforeBecomesATheme(): void
    {
        $client = self::createClient();
        $jazz = TagFactory::createOne(['name' => 'Jazz', 'category' => Category::Concert]);
        $event = EventFactory::createOne(['name' => 'Concert de jazz', 'fromData' => null, 'sourceCategory' => $jazz, 'themes' => [], 'category' => null]);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        self::assertSame('', $form['app_event[category]']->getValue(), 'Nothing chosen yet');
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        $saved = EventFactory::find(['id' => $event->getId()]);
        self::assertNull($saved->getSourceCategory());
        self::assertSame(['Jazz'], $saved->getThemes()->map(static fn ($tag) => $tag->getName())->getValues());
        self::assertSame(Category::Concert, $saved->getCategory());
    }

    public function testTheFirstEventOfAMemberIsPublishedInTheirName(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'Swing Toulouse', 'verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $client->submit($this->newEventForm($client, 'Soirée swing au Bikini'));

        $publisher = EventFactory::find(['name' => 'Soirée swing au Bikini'])->getPublisher();
        self::assertSame('Swing Toulouse', $publisher?->getName());
        self::assertSame($user->getId(), $publisher->getOwner()?->getId());
    }

    /**
     * An event is the publisher's whose pages it was created on, not the member's first one.
     */
    public function testAnEventIsThePublishersOfThePageItWasCreatedOn(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        PublisherFactory::createOne(['owner' => $user, 'name' => 'Swing Toulouse']);
        $second = PublisherFactory::createOne(['owner' => $user, 'name' => 'Le Bikini']);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $client->request('GET', '/espace-perso/organisateurs/le-bikini/evenements/nouveau')->filter('form[name="app_event"]')->form();
        $client->submit($this->fillEventForm($form, 'Soirée swing au Bikini'));

        self::assertResponseRedirects('/espace-perso/organisateurs/le-bikini/evenements');
        self::assertSame($second->getId(), EventFactory::find(['name' => 'Soirée swing au Bikini'])->getPublisher()?->getId());
    }

    public function testTheNextEventsOfAMemberGoToTheirPublisher(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $publisher = PublisherFactory::createOne(['owner' => $user, 'name' => 'Le Bikini']);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $client->submit($this->newEventForm($client, 'Soirée swing au Bikini'));

        self::assertSame($publisher->getId(), EventFactory::find(['name' => 'Soirée swing au Bikini'])->getPublisher()?->getId());
        self::assertSame(1, PublisherFactory::count(['owner' => $user]));
    }

    /**
     * The browser refuses a heavier poster before sending the form (assets/js/listeners/file-max-size.js): sent, it
     * went over post_max_size and the member lost the whole form.
     */
    public function testThePosterFieldGivesTheBrowserTheMaximumWeight(): void
    {
        $client = self::createClient();
        $member = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $client->loginUser($member);

        $crawler = $client->request('GET', self::organizerPath($member, 'evenements/nouveau'));

        self::assertResponseIsSuccessful();
        self::assertSame(
            (string) ImageFormats::MAX_SIZE,
            $crawler->filter('form[name="app_event"] input[type="file"][name="app_event[imageFile][file]"]')->attr('data-max-size'),
        );
    }

    /**
     * A poster over upload_max_filesize (docker/php.ini) reaches the form without its file: the form says why and
     * keeps what the member filled in.
     */
    public function testAPosterTooHeavyForPhpKeepsTheForm(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['verified' => true, 'enabled' => true]));
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $form = $this->newEventForm($client, 'Soirée swing au Bikini');
        $poster = $form['app_event[imageFile][file]'];
        self::assertInstanceOf(FileFormField::class, $poster);
        $poster->setErrorCode(\UPLOAD_ERR_INI_SIZE);

        $crawler = $client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="app_event"]', 'Le fichier est trop volumineux');
        self::assertSame('Soirée swing au Bikini', $crawler->filter('input[name="app_event[name]"]')->attr('value'));
        self::assertSame(0, EventFactory::count(['name' => 'Soirée swing au Bikini']));
    }

    /**
     * Its author goes, and their message is the first comment of the event.
     */
    public function testTheAuthorOfANewEventGoesAndCommentsIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée swing au Bikini');
        $form['app_event[comment]'] = 'On vous attend nombreux !';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($user));
        $event = EventFactory::find(['name' => 'Soirée swing au Bikini']);
        self::assertSame(1, $event->getParticipations());
        self::assertSame(1, UserEventFactory::count(['user' => $user, 'event' => $event, 'going' => true]));
        self::assertSame(1, CommentFactory::count(['user' => $user, 'event' => $event, 'comment' => 'On vous attend nombreux !']));
    }

    /**
     * An imported event changed by its member is dated as changed now, as a change of its source would be.
     */
    public function testEditingAnImportedEventDatesItsChange(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne([
            'name' => 'Concert de jazz',
            'externalId' => 'jazz-42',
            'externalOrigin' => 'openagenda',
            'externalUpdatedAt' => new DateTimeImmutable('-1 month'),
        ]);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $form = $crawler->filter('form[name="app_event"]')->form();
        $form['app_event[name]'] = 'Concert de jazz manouche';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        self::assertGreaterThan(new DateTimeImmutable('-1 minute'), EventFactory::find(['id' => $event->getId()])->getExternalUpdatedAt());
    }

    /**
     * A date row added then left empty comes back as null (BY-NIGHTFR-66Y).
     */
    public function testAnEmptyDateRowIsIgnored(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée swing tous les jeudis');
        $values = $form->getPhpValues();
        $day = new DateTimeImmutable('+2 weeks')->format('Y-m-d');
        $values['app_event']['timesheets'] = [
            ['dateRange' => ['from' => $day, 'to' => $day], 'hours' => '20h'],
            ['dateRange' => ['from' => '', 'to' => ''], 'hours' => ''],
        ];
        $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertResponseRedirects(self::organizerPath($user));
        self::assertCount(1, EventFactory::find(['name' => 'Soirée swing tous les jeudis'])->getTimesheets());
    }

    public function testTheDatesWithoutHoursOfTheirOwnTakeTheDefaultSlot(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée swing du jeudi');
        $values = $form->getPhpValues();
        $first = new DateTimeImmutable('+2 weeks')->format('Y-m-d');
        $second = new DateTimeImmutable('+3 weeks')->format('Y-m-d');
        $third = new DateTimeImmutable('+4 weeks')->format('Y-m-d');
        $values['app_event']['startTime'] = '20:00';
        $values['app_event']['endTime'] = '23:30';
        $values['app_event']['timesheets'] = [
            ['dateRange' => ['from' => $first, 'to' => $first], 'startTime' => '', 'endTime' => '', 'hours' => ''],
            ['dateRange' => ['from' => $second, 'to' => $second], 'startTime' => '15:00', 'endTime' => '', 'hours' => ''],
            ['dateRange' => ['from' => $third, 'to' => $third], 'startTime' => '', 'endTime' => '', 'hours' => 'Horaires à venir'],
        ];
        $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertResponseRedirects(self::organizerPath($user));
        $event = EventFactory::find(['name' => 'Soirée swing du jeudi']);
        $sessions = [];
        foreach ($event->getTimesheets() as $timesheet) {
            $sessions[(string) $timesheet->getStartAt()?->format('Y-m-d')] = [$timesheet->getStartTime()?->format('H:i'), $timesheet->getEndTime()?->format('H:i'), $timesheet->getHours()];
        }

        ksort($sessions);
        self::assertSame([
            $first => ['20:00', '23:30', null],
            $second => ['15:00', null, null],
            $third => [null, null, 'Horaires à venir'],
        ], $sessions, 'The default fills the dates without hours, not those with their own times or precisions');
        self::assertSame('20:00', $event->getStartTime()?->format('H:i'), 'The event starts with its first date');
    }

    public function testADefaultTypedAsTextIsASlot(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée swing du vendredi');
        $values = $form->getPhpValues();
        $day = new DateTimeImmutable('+2 weeks')->format('Y-m-d');
        $values['app_event']['hours'] = 'de 21h à minuit';
        $values['app_event']['timesheets'] = [['dateRange' => ['from' => $day, 'to' => $day], 'startTime' => '', 'endTime' => '', 'hours' => '']];
        $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertResponseRedirects(self::organizerPath($user));
        $event = EventFactory::find(['name' => 'Soirée swing du vendredi']);
        self::assertNull($event->getHours());
        $timesheet = $event->getTimesheets()->first();
        self::assertNotFalse($timesheet);
        self::assertSame(['21:00', '00:00'], [$timesheet->getStartTime()?->format('H:i'), $timesheet->getEndTime()?->format('H:i')]);
    }

    public function testTheSlotEveryDateSharesIsShownAsTheDefault(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        foreach (['+2 weeks', '+3 weeks'] as $date) {
            EventTimesheetFactory::new()->on($date)->create(['event' => $event, 'startTime' => new DateTimeImmutable('20:00'), 'endTime' => new DateTimeImmutable('23:00')]);
        }

        $client->loginUser($event->getUser());

        $form = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()))->filter('form[name="app_event"]')->form();
        self::assertSame('20:00', $form['app_event[startTime]']->getValue());
        self::assertSame('23:00', $form['app_event[endTime]']->getValue());
        self::assertSame('', $form['app_event[timesheets][0][startTime]']->getValue(), 'The dates follow the default');

        // Saved as is, the dates keep their slot
        $client->submit($form);
        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        foreach (EventFactory::find(['id' => $event->getId()])->getTimesheets() as $timesheet) {
            self::assertSame(['20:00', '23:00'], [$timesheet->getStartTime()?->format('H:i'), $timesheet->getEndTime()?->format('H:i')]);
        }
    }

    public function testADateWithPrecisionsKeepsTheSharedSlotOnceSaved(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        foreach (['+2 weeks' => null, '+3 weeks' => 'Salle B'] as $date => $hours) {
            EventTimesheetFactory::new()->on($date)->create(['event' => $event, 'startTime' => new DateTimeImmutable('20:00'), 'endTime' => new DateTimeImmutable('23:00'), 'hours' => $hours]);
        }

        $client->loginUser($event->getUser());

        $form = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()))->filter('form[name="app_event"]')->form();
        self::assertSame('20:00', $form['app_event[startTime]']->getValue());
        self::assertSame('', $form['app_event[timesheets][0][startTime]']->getValue(), 'The date without precisions follows the default');
        // The default only fills the dates with neither times nor precisions: this one shows its own times
        self::assertSame('20:00', $form['app_event[timesheets][1][startTime]']->getValue());
        self::assertSame('23:00', $form['app_event[timesheets][1][endTime]']->getValue());

        $client->submit($form);
        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        $sessions = [];
        foreach (EventFactory::find(['id' => $event->getId()])->getTimesheets() as $timesheet) {
            $sessions[] = [$timesheet->getStartTime()?->format('H:i'), $timesheet->getEndTime()?->format('H:i'), $timesheet->getHours()];
        }

        self::assertSame([['20:00', '23:00', null], ['20:00', '23:00', 'Salle B']], $sessions);
    }

    public function testASingleDateIsShownAsTheEventsOwn(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        $day = new DateTimeImmutable('+2 weeks')->format('Y-m-d');
        EventTimesheetFactory::new()->on($day, 'Salle B')->create(['event' => $event, 'startTime' => new DateTimeImmutable('20:00'), 'endTime' => new DateTimeImmutable('23:00')]);

        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        self::assertSame('single', $crawler->filter('[data-date-mode]')->attr('data-date-mode'));
        $form = $crawler->filter('form[name="app_event"]')->form();
        self::assertFalse($form->has('app_event[timesheets][0][startTime]'), 'No list of dates');
        self::assertSame([$day, $day], [$form['app_event[dateRange][from]']->getValue(), $form['app_event[dateRange][to]']->getValue()]);
        self::assertSame(['20:00', '23:00', 'Salle B'], [$form['app_event[startTime]']->getValue(), $form['app_event[endTime]']->getValue(), $form['app_event[hours]']->getValue()]);

        // Saved as is, the date becomes the event's own
        $client->submit($form);
        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        $event = EventFactory::find(['id' => $event->getId()]);
        self::assertCount(0, $event->getTimesheets());
        self::assertSame([$day, $day], [$event->getStartDate()?->format('Y-m-d'), $event->getEndDate()?->format('Y-m-d')]);
        self::assertSame(['20:00', '23:00', 'Salle B'], [$event->getStartTime()?->format('H:i'), $event->getEndTime()?->format('H:i'), $event->getHours()]);
    }

    public function testSeveralDatesShowTheirList(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();
        foreach (['+2 weeks', '+3 weeks'] as $date) {
            EventTimesheetFactory::new()->on($date)->create(['event' => $event]);
        }

        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        self::assertSame('multiple', $crawler->filter('[data-date-mode]')->attr('data-date-mode'));
        self::assertSame('true', $crawler->filter('[data-date-mode-choice="multiple"]')->attr('aria-pressed'));
    }

    public function testTheHoursOfASingleDateTypedAsTextAreItsTimes(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée swing du vendredi');
        $form['app_event[hours]'] = 'de 21h à minuit';
        $client->submit($form);

        self::assertResponseRedirects(self::organizerPath($user));
        $event = EventFactory::find(['name' => 'Soirée swing du vendredi']);
        self::assertCount(0, $event->getTimesheets());
        self::assertNull($event->getHours());
        self::assertSame(['21:00', '00:00'], [$event->getStartTime()?->format('H:i'), $event->getEndTime()?->format('H:i')]);
    }

    public function testCreatingADraftSavesItOffTheSite(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $client->submit($this->newEventForm($client, 'Soirée swing en préparation', 'app_event[saveDraft]'));

        self::assertResponseRedirects(self::organizerPath($user));
        self::assertTrue(EventFactory::find(['name' => 'Soirée swing en préparation'])->isDraft());
    }

    public function testSavingAnEventAsDraftTakesItOffTheSite(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['draft' => false]);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $client->submit($crawler->selectButton('app_event[saveDraft]')->form());

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        self::assertTrue(EventFactory::find(['id' => $event->getId()])->isDraft());
    }

    public function testTheMainButtonPutsADraftOnline(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['draft' => true]);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));
        $client->submit($crawler->selectButton("Publier l'événement")->form());

        self::assertResponseRedirects(self::organizerPath($event->getUser()));
        self::assertFalse(EventFactory::find(['id' => $event->getId()])->isDraft());
    }

    /**
     * Enter in a field sends the form with its first submit button: the publish one, written before the draft one
     * although it is shown after it.
     */
    public function testTheFirstSubmitButtonOfTheFormPublishes(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne(['draft' => true]);
        $client->loginUser($event->getUser());

        $crawler = $client->request('GET', self::organizerPath($event->getUser(), 'evenements/' . $event->getId()));

        // The delete button sits in the bar but belongs to the delete form (its form attribute)
        $buttons = $crawler->filter('form[name="app_event"] button[type="submit"]:not([form])');
        self::assertSame("Publier l'événement", $buttons->first()->text());
        self::assertSame('app_event[saveDraft]', $buttons->eq(1)->attr('name'));
    }

    public function testACreationWithoutTheTokenOfItsPageSavesNothing(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $form = $this->newEventForm($client, 'Soirée forgée');
        $form['app_event[_token]'] = 'forged';
        $client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(0, EventFactory::count(['name' => 'Soirée forgée']));
    }

    public function testTheEventsToComeOfTheVenueAreRecountedOnceItsEventIsCreatedOrDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $france = CountryFactory::createOne(['id' => 'FR', 'name' => 'France', 'postalCodeRegex' => '^\\d{5}$']);
        $client->loginUser($user);

        $client->submit($this->newEventForm($client, 'Soirée swing au Bikini'));
        $this->handleRecounts();

        $event = EventFactory::find(['name' => 'Soirée swing au Bikini']);
        self::assertSame(1, $event->getPlace()?->getUpcomingEvents());
        self::assertSame(1, CountryFactory::find(['id' => 'FR'])->getUpcomingEvents());

        $crawler = $client->request('GET', self::organizerPath($user));
        $client->submit($crawler->filter(\sprintf('form.form-delete-%d', $event->getId()))->form());
        $this->handleRecounts();

        self::assertSame(0, CountryFactory::find(['id' => $france->getId()])->getUpcomingEvents());
    }

    /**
     * The publish button of a new event, or of a draft, first asks for the events already online it likely repeats; a
     * published event has nothing left to publish.
     */
    public function testThePublishButtonAsksForTheLikelyDuplicates(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $draft = EventFactory::createOne(['user' => $user, 'draft' => true]);
        $published = EventFactory::createOne(['user' => $user]);
        $client->loginUser($user);

        $crawler = $client->request('GET', self::organizerPath($user, 'evenements/nouveau'));
        self::assertSame(self::organizerPath($user, 'evenements/nouveau/doublons'), $crawler->filter('form[name="app_event"]')->attr('data-duplicates-url'));

        $crawler = $client->request('GET', self::organizerPath($user, 'evenements/' . $draft->getId()));
        self::assertSame(self::organizerPath($user, 'evenements/' . $draft->getId() . '/doublons'), $crawler->filter('form[name="app_event"]')->attr('data-duplicates-url'));

        $crawler = $client->request('GET', self::organizerPath($user, 'evenements/' . $published->getId()));
        self::assertNull($crawler->filter('form[name="app_event"]')->attr('data-duplicates-url'));
    }

    /**
     * The form as filled in is searched, and nothing is saved.
     */
    public function testTheLikelyDuplicatesOfANewEventAreListed(): void
    {
        $client = self::createClient();
        $twin = EventFactory::createOne(['name' => 'Soirée swing', 'fromData' => 'Open Agenda']);
        $member = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $client->loginUser($member);

        $queries = $this->stubDuplicateSearch([$twin]);
        $crawler = $client->request('POST', self::organizerPath($member, 'evenements/nouveau/doublons'), ['app_event' => $this->newEventFields('Soirée swing au Bikini')]);

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a.list-group-item');
        self::assertCount(1, $link);
        self::assertSame('_blank', $link->attr('target'), 'The form stays as filled in');
        self::assertStringEndsWith(\sprintf('--%d', $twin->getId()), (string) $link->attr('href'));
        self::assertStringContainsString('Soirée swing', $link->text());
        self::assertStringContainsString("Source\u{a0}: Open Agenda", $link->text());

        self::assertSame('Soirée swing au Bikini', $queries[0]['query']['bool']['must'][0]['multi_match']['query']);
        self::assertSame(0, EventFactory::count(['name' => 'Soirée swing au Bikini']), 'Only searched');
    }

    public function testNoLikelyDuplicateAnswersNothing(): void
    {
        $client = self::createClient();
        $member = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $client->loginUser($member);

        $this->stubDuplicateSearch([]);
        $client->request('POST', self::organizerPath($member, 'evenements/nouveau/doublons'), ['app_event' => $this->newEventFields('Soirée swing au Bikini')]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * The publish button of a draft's preview has no form: the draft is searched as saved, itself left out.
     */
    public function testTheLikelyDuplicatesOfADraftAreSearchedAsSaved(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $draft = EventFactory::createOne(['user' => $user, 'draft' => true, 'name' => 'Soirée swing']);
        $mine = EventFactory::createOne(['user' => $user, 'name' => 'Soirée swing']);
        $client->loginUser($user);

        $queries = $this->stubDuplicateSearch([$mine]);
        $crawler = $client->request('GET', self::organizerPath($user, 'evenements/' . $draft->getId() . '/doublons'));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Publié par vous', $crawler->filter('a.list-group-item')->text());
        self::assertEquals([['ids' => ['values' => [(string) $draft->getId()]]]], $queries[0]['query']['bool']['must_not']);
    }

    public function testTheDuplicatesOfAnotherMembersDraftAreNotShown(): void
    {
        $client = self::createClient();
        $draft = EventFactory::createOne(['draft' => true]);
        $member = UserFactory::createOne(['verified' => true, 'enabled' => true]);
        $client->loginUser($member);

        $client->request('GET', self::organizerPath($member, 'evenements/' . $draft->getId() . '/doublons'));

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAMemberWhoCannotPublishCannotSearchTheDuplicates(): void
    {
        $client = self::createClient();
        $member = UserFactory::createOne(['verified' => false, 'enabled' => true]);
        $client->loginUser($member);

        $client->request('POST', self::organizerPath($member, 'evenements/nouveau/doublons'), ['app_event' => $this->newEventFields('Soirée swing')]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAVisitorCannotSearchTheDuplicates(): void
    {
        $client = self::createClient();

        $client->request('POST', self::organizerPath(UserFactory::createOne(), 'evenements/nouveau/doublons'), ['app_event' => $this->newEventFields('Soirée swing')]);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    /**
     * @param string|null $button The name of the submit button to send the form with, none by default
     */
    /**
     * The new event form as "Publier un événement" leads to it: through the creation of the member's organizer page
     * when they have none, else on their first one's.
     */
    private function newEventForm(KernelBrowser $client, string $name, ?string $button = null): Form
    {
        $client->request('GET', '/espace-perso/nouvelle-soiree');
        if ($client->getResponse()->isRedirect('/espace-perso/nouvelle-page-organisateur?suite=nouvel-evenement')) {
            $client->submit($client->followRedirect()->selectButton('Créer la page')->form());
        }

        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();

        return $this->fillEventForm((null === $button ? $crawler->filter('form[name="app_event"]') : $crawler->selectButton($button))->form(), $name);
    }

    private function fillEventForm(Form $form, string $name): Form
    {
        $form['app_event[name]'] = $name;
        $form['app_event[description]'] = 'Une grande soirée de danse swing, avec initiation pour les débutants.';
        $form['app_event[dateRange][from]'] = new DateTimeImmutable('+1 week')->format('Y-m-d');
        $form['app_event[dateRange][to]'] = new DateTimeImmutable('+1 week')->format('Y-m-d');
        $form['app_event[place][name]'] = 'Le Bikini';
        $form['app_event[place][street]'] = 'Rue Théodore Monod';
        $form['app_event[place][city][name]'] = 'Ramonville-Saint-Agne';
        $form['app_event[place][city][postalCode]'] = '31520';
        $form['app_event[place][country]'] = 'FR';

        return $form;
    }

    /**
     * The fields of the new event form, as the page sends them to search the likely duplicates.
     *
     * @return array<string, mixed>
     */
    private function newEventFields(string $name): array
    {
        $day = new DateTimeImmutable('+1 week')->format('Y-m-d');

        return [
            'name' => $name,
            'dateRange' => ['from' => $day, 'to' => $day],
            'place' => [
                'name' => 'Le Bikini',
                'street' => 'Rue Théodore Monod',
                'city' => ['name' => 'Ramonville-Saint-Agne', 'postalCode' => '31520'],
                'country' => 'FR',
            ],
        ];
    }

    /**
     * Elasticsearch, which the tests have none of, finds the events given. Only for the next request: the client
     * boots a new kernel for the one after.
     *
     * @param list<Event> $events
     *
     * @return ArrayObject<int, array<string, mixed>> the queries sent
     */
    private function stubDuplicateSearch(array $events): ArrayObject
    {
        /** @var ArrayObject<int, array<string, mixed>> $queries */
        $queries = new ArrayObject();
        $finder = $this->createStub(PaginatedFinderInterface::class);
        $finder->method('find')->willReturnCallback(static function (Query $query) use ($events, $queries): array {
            $queries[] = $query->toArray();

            return $events;
        });

        $manager = $this->createStub(RepositoryManagerInterface::class);
        $manager->method('getRepository')->willReturn(new EventElasticaRepository($finder));
        self::getContainer()->set('fos_elastica.manager.orm', $manager);

        return $queries;
    }

    /**
     * What the async worker does with the recounts the requests sent.
     */
    private function handleRecounts(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $handler = self::getContainer()->get(RecountUpcomingEventsHandler::class);
        self::assertInstanceOf(RecountUpcomingEventsHandler::class, $handler);

        $recounts = 0;
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof RecountUpcomingEvents) {
                $handler($message);
                ++$recounts;
            }
        }

        self::assertGreaterThan(0, $recounts);
        $transport->reset();
    }
}
