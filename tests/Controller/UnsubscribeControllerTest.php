<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\EmailList;
use App\Factory\FollowFactory;
use App\Factory\UserFactory;
use App\Security\UnsubscribeUrl;
use App\Tests\AppWebTestCase;
use DateInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\UriSigner;

final class UnsubscribeControllerTest extends AppWebTestCase
{
    /**
     * @return iterable<string, array{EmailList}>
     */
    public static function provideLists(): iterable
    {
        yield 'weekend selection' => [EmailList::WeekendDigest];
        yield 'follow alerts' => [EmailList::FollowAlerts];
        yield 'outing alerts' => [EmailList::OutingAlerts];
        yield 'publishers news' => [EmailList::PublisherNews];
    }

    /**
     * Each list keeps the path of its links already sent.
     */
    #[DataProvider('provideLists')]
    public function testEachListKeepsItsPath(EmailList $list): void
    {
        self::createClient();
        $user = $this->subscriber();

        self::assertStringStartsWith('https://by-night.test' . \sprintf(self::path($list), $user->getId()) . '?', $this->url($user, $list));
    }

    #[DataProvider('provideLists')]
    public function testOpeningTheLinkOnlyAsksForAConfirmation(EmailList $list): void
    {
        $client = self::createClient();
        $user = $this->subscriber();

        // Mail scanners open every link of an e-mail
        $client->request('GET', $this->url($user, $list));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSelectorTextContains('h1', self::question($list));
        self::assertTrue($list->isSubscribed(UserFactory::find(['id' => $user->getId()])));
    }

    #[DataProvider('provideLists')]
    public function testTheConfirmationUnsubscribes(EmailList $list): void
    {
        $client = self::createClient();
        $user = $this->subscriber();

        $client->request('GET', $this->url($user, $list));
        $client->submitForm('Me désinscrire');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', "C'est noté");
        self::assertFalse($list->isSubscribed(UserFactory::find(['id' => $user->getId()])));
    }

    /**
     * RFC 8058: the mailbox's own "Se désabonner" button posts to the link of the List-Unsubscribe header, and reads
     * nothing back.
     */
    #[DataProvider('provideLists')]
    public function testTheMailboxButtonUnsubscribesInOnePost(EmailList $list): void
    {
        $client = self::createClient();
        $user = $this->subscriber();

        $client->request('POST', $this->url($user, $list), ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseIsSuccessful();
        self::assertSame('', $client->getResponse()->getContent());
        self::assertFalse($list->isSubscribed(UserFactory::find(['id' => $user->getId()])));
    }

    public function testAMemberAlreadyUnsubscribedIsToldSo(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['publisherNews' => false]);

        $client->request('GET', $this->url($user, EmailList::PublisherNews));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Vous êtes déjà désinscrit');
    }

    public function testTheFollowsAreKept(): void
    {
        $client = self::createClient();
        $user = $this->subscriber();

        $client->request('POST', $this->url($user, EmailList::FollowAlerts), ['List-Unsubscribe' => 'One-Click']);

        self::assertSame(1, FollowFactory::count(['user' => $user]));
    }

    #[DataProvider('provideLists')]
    public function testALinkForAnotherMemberIsRefused(EmailList $list): void
    {
        $client = self::createClient();
        $user = $this->subscriber();
        $other = $this->subscriber();

        $client->request('POST', str_replace('/' . $user->getId(), '/' . $other->getId(), $this->url($user, $list)), ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseStatusCodeSame(404);
        self::assertTrue($list->isSubscribed(UserFactory::find(['id' => $other->getId()])));
    }

    #[DataProvider('provideLists')]
    public function testALinkWithoutItsSignatureIsRefused(EmailList $list): void
    {
        $client = self::createClient();
        $user = $this->subscriber();

        $client->request('POST', \sprintf(self::path($list), $user->getId()), ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A link of one list does not unsubscribe from another: the signature covers the path.
     */
    public function testALinkOfAnotherListIsRefused(): void
    {
        $client = self::createClient();
        $user = $this->subscriber();
        $url = $this->url($user, EmailList::WeekendDigest);

        $client->request('POST', str_replace('/newsletter/', '/abonnements/', $url), ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseStatusCodeSame(404);
        self::assertTrue(EmailList::FollowAlerts->isSubscribed(UserFactory::find(['id' => $user->getId()])));
    }

    /**
     * The links sent before the lists shared their signer keep working: the same URL signed for a year.
     */
    public function testALinkSignedBeforeStillUnsubscribes(): void
    {
        $client = self::createClient();
        $user = $this->subscriber();
        $url = self::getContainer()->get(UriSigner::class)->sign('https://by-night.test/alertes-sorties/' . $user->getId() . '/desabonnement', new DateInterval('P1Y'));

        $client->request('POST', $url, ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseIsSuccessful();
        self::assertFalse(UserFactory::find(['id' => $user->getId()])->isOutingAlerts());
    }

    /**
     * The path of its links already sent, which each list keeps.
     */
    private static function path(EmailList $list): string
    {
        return match ($list) {
            EmailList::WeekendDigest => '/newsletter/desinscription/%d',
            EmailList::FollowAlerts => '/abonnements/desinscription/%d',
            EmailList::OutingAlerts => '/alertes-sorties/%d/desabonnement',
            EmailList::PublisherNews => '/nouveautes-organisateurs/desinscription/%d',
        };
    }

    private static function question(EmailList $list): string
    {
        return match ($list) {
            EmailList::WeekendDigest => 'Ne plus recevoir la sélection du week-end',
            EmailList::FollowAlerts => 'Ne plus recevoir les nouveaux événements que vous suivez',
            EmailList::OutingAlerts => 'Ne plus être prévenu des changements de vos sorties',
            EmailList::PublisherNews => 'Ne plus recevoir nos nouveautés',
        };
    }

    private function subscriber(): User
    {
        $user = UserFactory::createOne(['weekendDigest' => true, 'followAlerts' => true, 'publisherNews' => true]);
        FollowFactory::createOne(['user' => $user]);

        return $user;
    }

    private function url(User $user, EmailList $list): string
    {
        return self::getContainer()->get(UnsubscribeUrl::class)->generate($user, $list);
    }
}
