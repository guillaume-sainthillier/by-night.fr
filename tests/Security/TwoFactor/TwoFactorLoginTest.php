<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Security\TwoFactor;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Factory\WebauthnKeyFactory;
use App\Security\TwoFactor\HashedBackupCodeManager;
use App\Tests\AppWebTestCase;
use App\Tests\Security\LogsInByRememberMe;
use OTPHP\TOTP;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

use function Zenstruck\Foundry\Persistence\refresh_all;
use function Zenstruck\Foundry\Persistence\save;

/**
 * A login with the password asks for the second factor of a User who turned one on (config/packages/scheb_2fa.yaml):
 * the code of the authenticator app, a recovery code or a passkey, on the /2fa form.
 */
#[RequiresPhpExtension('mjml')]
final class TwoFactorLoginTest extends AppWebTestCase
{
    use LogsInByRememberMe;

    private const string PASSWORD = 'mot-de-passe';

    private KernelBrowser $client;

    /** One per test: the login throttling counts the attempts per address, in a pool that outlives the test */
    private string $email;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->email = \sprintf('membre-%s@example.com', bin2hex(random_bytes(6)));
    }

    public function testAUserWithoutSecondFactorLogsInWithTheirPasswordOnly(): void
    {
        $this->createUser();

        $this->logInWithPassword();

        self::assertResponseRedirects('/espace-perso/mes-soirees');
    }

    public function testTheCodeOfTheAuthenticatorAppCompletesTheLogin(): void
    {
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->logInWithPassword();
        self::assertResponseRedirects('/2fa');

        // Between the password and the second factor, even a page without rule of access_control is closed: the access
        // listener of scheb/2fa still finds the token, through the untracked token storage (TwoFactorAccessListenerPass)
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/2fa');
        // The member pages too
        $this->client->request('GET', '/espace-perso/mes-soirees');
        self::assertResponseRedirects('/2fa');

        $crawler = $this->client->request('GET', '/2fa');
        self::assertSelectorExists('.otp[data-bs-toggle="otp"] input.otp-input[maxlength="6"][autocomplete="one-time-code"]');
        // No passkey on the account: no passkey form
        self::assertSelectorNotExists('form.js-webauthn');

        $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => $this->totpCode($user)]);

        // On to the page asked for before the second factor
        self::assertResponseRedirects('https://by-night.test/espace-perso/mes-soirees');
        $this->assertLoggedIn();
    }

    /**
     * A code accepted once is refused for a minute (code_reuse_cache): one seen over a shoulder or caught by a phishing
     * page does not open a second session
     */
    public function testACodeOfTheAuthenticatorAppServesOnce(): void
    {
        $secret = TOTP::generate()->getSecret();
        $this->createUser(['googleAuthenticatorSecret' => $secret]);
        $code = TOTP::createFromSecret($secret)->now();

        $this->logInWithPassword();
        $this->client->submit($this->form($this->client->request('GET', '/2fa'), 'totp'), ['_auth_code' => $code]);
        $this->assertLoggedIn();

        $this->client->request('GET', '/logout');
        $this->logInWithPassword();
        $this->client->submit($this->form($this->client->request('GET', '/2fa'), 'totp'), ['_auth_code' => $code]);

        self::assertResponseRedirects('/2fa');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Ce code a déjà servi');
    }

    /**
     * The phone's clock may drift: the code of the step 15 s before or after now is accepted too (leeway)
     */
    public function testACodeOfTheNeighbouringStepIsAccepted(): void
    {
        $secret = TOTP::generate()->getSecret();
        $this->createUser(['googleAuthenticatorSecret' => $secret]);

        $this->logInWithPassword();
        $this->client->submit($this->form($this->client->request('GET', '/2fa'), 'totp'), ['_auth_code' => TOTP::createFromSecret($secret)->at(time() - 15)]);

        $this->assertLoggedIn();
    }

    /**
     * The secret is stored encrypted under ENCRYPTION_KEY, with its key version (App\Doctrine\EncryptedTextType)
     */
    public function testTheSecretOfTheAuthenticatorAppIsStoredEncrypted(): void
    {
        $secret = TOTP::generate()->getSecret();
        $user = $this->createUser(['googleAuthenticatorSecret' => $secret]);

        $stored = (string) self::getContainer()->get('doctrine.dbal.default_connection')->fetchOne('SELECT google_authenticator_secret FROM `user` WHERE id = ?', [$user->getId()]);

        self::assertStringStartsWith('v1:', $stored);
        self::assertStringNotContainsString($secret, $stored);
        self::assertSame($secret, $user->getGoogleAuthenticatorSecret());
    }

    /**
     * The page the member logged in from (LoginTargetPath) is kept for after the second factor
     */
    public function testTheSecondFactorLeadsBackToThePageTheLoginCameFrom(): void
    {
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->client->request('GET', '/login?_target_path=' . rawurlencode('/toulouse/soiree/concert--42#participer'));
        $this->client->submitForm('Se connecter', ['username' => $this->email, 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/2fa');

        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => $this->totpCode($user)]);

        self::assertResponseRedirects('/toulouse/soiree/concert--42#participer');
    }

    public function testAWrongCodeKeepsTheUserOnTheSecondFactor(): void
    {
        $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->logInWithPassword();
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => '000000']);

        self::assertResponseRedirects('/2fa');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', "Ce code n'est pas valide");
        self::assertSelectorExists('form[action="/2fa_check"]');
    }

    public function testARecoveryCodeCompletesTheLoginOnce(): void
    {
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()], ['AAAAA-BBBBB', 'CCCCC-DDDDD', 'EEEEE-FFFFF']);
        [$first, , $third] = $user->getBackupCodes() ?? [];

        $this->logInWithPassword();
        $crawler = $this->client->request('GET', '/2fa');
        self::assertSelectorExists('input#_backup_code[inputmode="text"][autocapitalize="characters"][autocomplete="off"][spellcheck="false"]');
        // In any case, with spaces in place of the dash
        $this->client->submit($this->form($crawler, 'backup_code'), ['_auth_code' => ' ccccc ddddd ']);

        self::assertResponseRedirects('/espace-perso/mes-soirees');
        // Still a JSON list of hashes once a code in the middle is gone
        self::assertSame([$first, $third], $user->getBackupCodes());
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailHeaderSame($email, 'Subject', 'Code de secours utilisé - By Night');
        self::assertEmailTextBodyContains($email, 'Il vous en reste 2.');

        $this->client->request('GET', '/logout');
        $this->logInWithPassword();
        $this->client->submit($this->form($this->client->request('GET', '/2fa'), 'backup_code'), ['_auth_code' => 'CCCCC-DDDDD']);
        self::assertResponseRedirects('/2fa');
    }

    /**
     * The codes printed before the codes were hashed, 8 characters, still work
     */
    public function testARecoveryCodeOfTheFormerFormatCompletesTheLogin(): void
    {
        $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()], ['ABCD-EFGH']);

        $this->logInWithPassword();
        $this->client->submit($this->form($this->client->request('GET', '/2fa'), 'backup_code'), ['_auth_code' => 'abcd-efgh']);

        self::assertResponseRedirects('/espace-perso/mes-soirees');
    }

    /**
     * A member with a passkey alone gets the field of the recovery codes too
     */
    public function testAMemberWithAPasskeyAloneCanTypeARecoveryCode(): void
    {
        $user = $this->createUser();
        $this->registerPasskey($user);
        $this->client->request('GET', '/logout');

        $this->logInWithPassword();
        $crawler = $this->client->request('GET', '/2fa');

        self::assertSelectorExists('input#_backup_code');
        $this->client->submit($this->form($crawler, 'backup_code'), ['_auth_code' => 'AAAAA-BBBBB']);
        self::assertResponseRedirects('/espace-perso/mes-soirees');
    }

    public function testAPasskeyCompletesTheLogin(): void
    {
        $user = $this->createUser();
        $passkey = $this->registerPasskey($user);
        $this->client->request('GET', '/logout');

        $this->logInWithPassword();
        self::assertResponseRedirects('/2fa');
        $crawler = $this->client->request('GET', '/2fa');
        // A passkey alone: neither the TOTP form nor its separator
        self::assertSelectorNotExists('input[name="auth_type"][value="totp"]');

        $form = $this->form($crawler, 'webauthn');
        $options = (string) $crawler->filter('form.js-webauthn')->attr('data-webauthn-options');
        $this->client->submit($form, ['_auth_code' => $passkey->authenticate($options, $user->getWebauthnUserHandle())]);

        self::assertResponseRedirects('/espace-perso/mes-soirees');
        $key = $user->getWebauthnKeys()->first();
        self::assertNotFalse($key);
        self::assertNotNull($key->getLastUsedAt());
        self::assertSame(1, $key->counter);
    }

    public function testAPasskeyAnswerForAnotherChallengeIsRefused(): void
    {
        $user = $this->createUser();
        $passkey = $this->registerPasskey($user);
        $this->client->request('GET', '/logout');

        $this->logInWithPassword();
        $staleOptions = (string) $this->client->request('GET', '/2fa')->filter('form.js-webauthn')->attr('data-webauthn-options');
        // Each display of the form sends a new challenge: the answer to the previous one no longer counts
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->form($crawler, 'webauthn'), ['_auth_code' => $passkey->authenticate($staleOptions, $user->getWebauthnUserHandle())]);

        self::assertResponseRedirects('/2fa');
    }

    /**
     * A TOTP code typed in the passkey form, or the empty field of a cancelled prompt, is a wrong code, refused before
     * the library (App\Security\TwoFactor\PasskeyAuthenticator)
     */
    public function testAMalformedPasskeyAnswerIsAWrongCode(): void
    {
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);
        WebauthnKeyFactory::createOne(['user' => $user]);
        refresh_all();

        $this->logInWithPassword();
        foreach (['123456', '', '{"id": "x"}', '[1, 2]'] as $answer) {
            $crawler = $this->client->request('GET', '/2fa');
            $this->client->submit($this->form($crawler, 'webauthn'), ['_auth_code' => $answer]);

            self::assertResponseRedirects('/2fa');
        }
    }

    public function testRepeatedWrongCodesLockTheSecondFactorForAWhile(): void
    {
        // The limiters remember the failures in memory, kept as long as the kernel
        $this->client->disableReboot();
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->logInWithPassword();
        for ($i = 0; $i < 5; ++$i) {
            $crawler = $this->client->request('GET', '/2fa');
            $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => '00000' . $i]);
        }

        // Even the right code is refused once the attempts are spent
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => $this->totpCode($user)]);

        self::assertResponseRedirects('/2fa');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Trop de codes essayés');
    }

    /**
     * The check takes the stateless CSRF token of its form, as the login does (config/packages/security.yaml): a code
     * posted without it, or from another site, is refused before it is checked, and spends none of the attempts of the
     * second factor (the firewall's login throttling counts it, as it counts every post of the login form)
     */
    public function testACodePostedWithoutAValidCsrfTokenIsRefusedWithoutSpendingAnAttempt(): void
    {
        // The limiters remember the failures in memory, kept as long as the kernel
        $this->client->disableReboot();
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->logInWithPassword();
        $crawler = $this->client->request('GET', '/2fa');
        $code = ['auth_type' => 'totp', '_auth_code' => $this->totpCode($user)];
        $token = (string) $this->form($crawler, 'totp')->get('_csrf_token')->getValue();

        $this->client->request('POST', '/2fa_check', $code);
        self::assertResponseRedirects('/2fa');
        $this->client->request('POST', '/2fa_check', $code + ['_csrf_token' => $token], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseRedirects('/2fa');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Jeton CSRF invalide');
        self::assertInstanceOf(TwoFactorTokenInterface::class, self::getContainer()->get('security.untracked_token_storage')->getToken());
        self::assertSame(5, self::getContainer()->get('limiter.two_factor_check_user')->create((string) $user->getId())->consume(0)->getRemainingTokens());

        // The same code, from the form
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => $this->totpCode($user)]);

        self::assertResponseRedirects('https://by-night.test/espace-perso/mes-soirees');
        $this->assertLoggedIn();
    }

    /**
     * The providers of a login are frozen with its password: a secret removed meanwhile (from another session) makes
     * the check fail, not a 500
     */
    public function testATotpRemovedDuringTheLoginIsAFailureNotAnError(): void
    {
        $user = $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->logInWithPassword();
        $crawler = $this->client->request('GET', '/2fa');
        $user = UserFactory::find(['email' => $this->email]);
        $user->setGoogleAuthenticatorSecret(null);
        save($user);
        $this->client->submit($this->form($crawler, 'totp'), ['_auth_code' => '123456']);

        self::assertResponseRedirects('/2fa');
    }

    /**
     * The remember-me cookie is issued once the second factor is passed, and logs in again once the session is gone
     */
    public function testTheRememberMeCookieOfALoginWithItsSecondFactorLogsInAgain(): void
    {
        self::logInByRememberMe($this->client, self::createRememberedMember(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]));

        $this->client->request('GET', '/profile/edit');

        self::assertResponseIsSuccessful();
    }

    /**
     * A cookie issued before the second factor was turned on would skip it: the cookies are signed with the secret of
     * the app (config/packages/security.yaml), it no longer logs in
     */
    public function testTurningOnTheAuthenticatorAppInvalidatesTheRememberMeCookies(): void
    {
        $member = self::createRememberedMember();
        self::logInRemembered($this->client, $member);

        // From another session: the one the login rebooted the kernel for no longer holds the member
        $member = UserFactory::find(['email' => $member->getEmail()]);
        $member->setGoogleAuthenticatorSecret(TOTP::generate()->getSecret());
        save($member);
        self::forgetSession($this->client);
        $this->client->request('GET', '/profile/edit');

        self::assertResponseRedirects('/login');
    }

    /**
     * Signed with the passkeys of the account too
     */
    public function testAddingAPasskeyInvalidatesTheRememberMeCookies(): void
    {
        $member = self::createRememberedMember();
        self::logInRemembered($this->client, $member);

        WebauthnKeyFactory::createOne(['user' => $member]);
        self::forgetSession($this->client);
        $this->client->request('GET', '/profile/edit');

        self::assertResponseRedirects('/login');
    }

    public function testCancellingTheSecondFactorLogsOut(): void
    {
        $this->createUser(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);

        $this->logInWithPassword();
        $this->client->request('GET', '/logout');
        $this->client->request('GET', '/espace-perso/mes-soirees');

        self::assertResponseRedirects('/login');
    }

    /**
     * @param array<string, mixed> $attributes
     * @param list<string>         $backupCodes
     */
    private function createUser(array $attributes = [], array $backupCodes = []): User
    {
        $hasher = self::getContainer()->get(PasswordHasherFactoryInterface::class)->getPasswordHasher(User::class);

        return UserFactory::new()->withBackupCodes(...$backupCodes)->create([
            'email' => $this->email,
            'password' => $hasher->hash(self::PASSWORD),
            ...$attributes,
        ]);
    }

    private function logInWithPassword(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['username' => $this->email, 'password' => self::PASSWORD]);
    }

    /**
     * A passkey registered through the security page, the user logged in without a second factor
     */
    private function registerPasskey(User $user): SoftwarePasskey
    {
        $user->setBackupCodes(self::getContainer()->get(HashedBackupCodeManager::class)->hash(['AAAAA-BBBBB']));
        save($user);
        $this->client->loginUser($user);

        $passkey = new SoftwarePasskey('https://by-night.test');
        $crawler = $this->client->request('GET', '/profile/securite/cles/nouvelle');
        $options = (string) $crawler->filter('form.js-webauthn')->attr('data-webauthn-options');
        $this->client->submitForm('Créer la clé d’accès', [
            'passkey_registration[name]' => 'iPhone',
            'passkey_registration[credential]' => $passkey->register($options),
        ]);
        self::assertResponseRedirects('/profile/edit#security');

        return $passkey;
    }

    /**
     * A full login, past its second factor: no longer the TwoFactorToken scheb holds in between
     */
    private function assertLoggedIn(): void
    {
        $token = self::getContainer()->get('security.untracked_token_storage')->getToken();
        self::assertNotNull($token);
        self::assertNotInstanceOf(TwoFactorTokenInterface::class, $token);
    }

    private function totpCode(User $user): string
    {
        return TotpCodes::next((string) $user->getGoogleAuthenticatorSecret());
    }

    private function form(Crawler $crawler, string $authType): Form
    {
        return $crawler->filter('input[name="auth_type"][value="' . $authType . '"]')->closest('form')->form();
    }
}
