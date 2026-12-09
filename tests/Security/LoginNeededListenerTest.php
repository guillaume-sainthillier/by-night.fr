<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Security;

use App\Factory\EventFactory;
use App\Factory\UserFactory;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * A script's request that needs a login the member no longer has answers a 401 the scripts read, where the firewall
 * sends a page to the login.
 */
final class LoginNeededListenerTest extends AppWebTestCase
{
    use LogsInByRememberMe;

    public function testAVisitorsScriptIsToldToLogIn(): void
    {
        $client = self::createClient();
        $event = EventFactory::createOne();

        $this->requestByScript($client, 'PUT', \sprintf('/api/events/%d/participation', $event->getId()), ['going' => true]);

        $this->assertLoginNeeded($client);
    }

    public function testAVisitorsPageStillLeadsToTheLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/espace-perso/');

        self::assertResponseRedirects('/login');
    }

    public function testAMemberRememberedByCookieOnlyIsToldToLogInWhereTheFullLoginIsNeeded(): void
    {
        $client = self::createClient();
        self::logInByRememberMe($client, self::createRememberedMember());

        $this->requestByScript($client, 'GET', '/profile/securite/codes-de-secours');

        $this->assertLoginNeeded($client);
    }

    public function testALoggedInMembersRefusalStaysARefusal(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $event = EventFactory::createOne(['user' => UserFactory::createOne()]);

        $this->requestByScript($client, 'PATCH', \sprintf('/api/events/%d', $event->getId()), ['cancelled' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertResponseNotHasHeader('X-Login-Needed');
    }

    /**
     * As assets/js/utils/http.ts sends it
     *
     * @param array<string, mixed>|null $data
     */
    private function requestByScript(KernelBrowser $client, string $method, string $uri, ?array $data = null): void
    {
        $client->request($method, $uri, server: [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json',
        ], content: null === $data ? null : json_encode($data, \JSON_THROW_ON_ERROR));
    }

    private function assertLoginNeeded(KernelBrowser $client): void
    {
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHeaderSame('X-Login-Needed', '1');
        self::assertSame(['loginNeeded' => true], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }
}
