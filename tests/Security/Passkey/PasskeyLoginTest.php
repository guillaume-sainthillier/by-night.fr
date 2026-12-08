<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Security\Passkey;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Tests\AppWebTestCase;
use App\Tests\Security\TwoFactor\SoftwarePasskey;
use OTPHP\TOTP;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

use function Zenstruck\Foundry\Persistence\refresh;
use function Zenstruck\Foundry\Persistence\save;

/**
 * A passkey logs in without the password, nor a second factor: the webauthn authenticator of the main firewall, the
 * passkey registered through the security page and its answers signed for real by a software authenticator
 */
#[RequiresPhpExtension('mjml')]
final class PasskeyLoginTest extends AppWebTestCase
{
    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testTheLoginPageOffersThePasskeys(): void
    {
        $this->client->request('GET', '/login');

        self::assertSelectorExists('[data-passkey-login][data-passkey-login-options="/login/passkey/options"][data-passkey-login-result="/login/passkey"] button[data-passkey-login-button][hidden]');
        self::assertSelectorExists('input[name="username"][autocomplete="username webauthn"]');
    }

    public function testTheOptionsAskForAPasskeyVerifiedOnTheDeviceWithoutNamingOne(): void
    {
        $options = $this->requestOptions();

        self::assertNotEmpty($options['challenge']);
        self::assertSame('required', $options['userVerification']);
        self::assertSame([], $options['allowCredentials'] ?? []);
    }

    public function testAPasskeyVerifiedOnTheDeviceLogsInWithoutASecondFactor(): void
    {
        // A second factor the password would ask for
        $user = UserFactory::new()->create(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);
        $passkey = $this->registerPasskey($user);

        $response = $this->logInWithPasskey($passkey, $user);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $location = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['location'];
        self::assertSame('/espace-perso/mes-soirees', $location);
        $this->client->request('GET', $location);
        while ($this->client->getResponse()->isRedirect()) {
            self::assertStringNotContainsString('/2fa', (string) $this->client->getResponse()->headers->get('Location'));
            $this->client->followRedirect();
        }
        self::assertResponseIsSuccessful();
        self::assertSame($user->getId(), $this->getLoggedInUser()?->getId());
        $key = refresh($user)->getWebauthnKeys()->first();
        self::assertNotFalse($key);
        self::assertNotNull($key->getLastUsedAt());
        self::assertSame(1, $key->counter);
    }

    public function testAPasskeyLoginIsRemembered(): void
    {
        $user = UserFactory::createOne();
        $passkey = $this->registerPasskey($user);

        $this->logInWithPasskey($passkey, $user);

        self::assertResponseIsSuccessful();
        $cookies = $this->client->getCookieJar();
        self::assertNotNull($cookies->get('REMEMBERME'));
        // The cookie alone logs the member in again once the session is gone
        foreach ($cookies->all() as $cookie) {
            if ('REMEMBERME' !== $cookie->getName()) {
                $cookies->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
        $this->client->request('GET', '/espace-perso/abonnements');
        self::assertResponseIsSuccessful();
        self::assertSame($user->getId(), $this->getLoggedInUser()?->getId());
    }

    public function testAPasskeyOnlyPresentIsRefused(): void
    {
        $user = UserFactory::createOne();
        $passkey = $this->registerPasskey($user);

        $response = $this->logInWithPasskey($passkey, $user, userVerified: false);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('{"status":"error"}', $response->getContent());
        self::assertNull($this->getLoggedInUser());
    }

    public function testAnUnknownPasskeyIsRefused(): void
    {
        $user = UserFactory::createOne();
        $this->registerPasskey($user);

        $response = $this->logInWithPasskey(new SoftwarePasskey('https://by-night.test'), $user);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertNull($this->getLoggedInUser());
    }

    /**
     * A passkey registered through the security page, then logged out
     */
    private function registerPasskey(User $user): SoftwarePasskey
    {
        $user->setBackupCodes(['AAAA-BBBB']);
        save($user);
        $this->client->loginUser($user);

        $passkey = new SoftwarePasskey('https://by-night.test');
        $crawler = $this->client->request('GET', '/profile/securite/cles/nouvelle');
        $this->client->submitForm('Créer la clé d’accès', [
            'passkey_registration[name]' => 'iPhone',
            'passkey_registration[credential]' => $passkey->register((string) $crawler->filter('form.js-webauthn')->attr('data-webauthn-options')),
        ]);
        self::assertResponseRedirects('/profile/edit#security');
        $this->client->request('GET', '/logout');

        return $passkey;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestOptions(): array
    {
        $this->client->jsonRequest('POST', '/login/passkey/options', []);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function logInWithPasskey(SoftwarePasskey $passkey, User $user, bool $userVerified = true): Response
    {
        $options = (string) json_encode($this->requestOptions(), \JSON_THROW_ON_ERROR);
        $this->client->request(
            'POST',
            '/login/passkey',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $passkey->authenticate($options, $user->getWebauthnUserHandle(), $userVerified),
        );

        return $this->client->getResponse();
    }

    private function getLoggedInUser(): ?User
    {
        $user = self::getContainer()->get('security.untracked_token_storage')->getToken()?->getUser();

        return $user instanceof User ? $user : null;
    }
}
