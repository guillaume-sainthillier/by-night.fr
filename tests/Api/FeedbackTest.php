<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Api;

use ApiPlatform\Test\Client;
use App\Factory\UserFactory;
use App\Tests\AppApiTestCase;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Security\Core\User\UserInterface;

#[RequiresPhpExtension('mjml')]
final class FeedbackTest extends AppApiTestCase
{
    #[Override]
    protected static ?bool $alwaysBootKernel = true;

    public function testFeedbackRequiresAuthentication(): void
    {
        self::createClient()->request('POST', '/api/feedback', [
            'json' => ['message' => 'This is my feedback message'],
        ]);

        self::assertResponseRedirects('/login');
    }

    public function testFeedbackWithValidMessage(): void
    {
        $user = UserFactory::createOne();

        $this->createAuthenticatedClient($user)->request('POST', '/api/feedback', [
            'headers' => ['Accept' => 'application/json'],
            'json' => ['message' => 'This is my feedback message about the new system.'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseFormatSame('json');
        self::assertJsonContains([
            'message' => "Merci pour votre retour\u{a0}!",
        ]);
    }

    public function testFeedbackSendsEmail(): void
    {
        $user = UserFactory::createOne([
            'username' => 'testuser',
            'email' => 'testuser@example.com',
        ]);

        $this->createAuthenticatedClient($user)->request('POST', '/api/feedback', [
            'headers' => ['Accept' => 'application/json'],
            'json' => ['message' => 'This is my feedback message for email test.'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);

        $email = self::getMailerMessage();
        self::assertEmailHeaderSame($email, 'Subject', 'Feedback utilisateur - By Night');
        self::assertEmailAddressContains($email, 'To', 'support@by-night.fr');
        self::assertEmailAddressContains($email, 'Bcc', 'bcc@example.com');
        self::assertEmailAddressContains($email, 'Reply-To', 'testuser@example.com');
        self::assertEmailHtmlBodyContains($email, 'testuser');
        self::assertEmailHtmlBodyContains($email, 'testuser@example.com');
        self::assertEmailHtmlBodyContains($email, 'This is my feedback message for email test.');
        self::assertEmailTextBodyContains($email, 'testuser@example.com');
        self::assertEmailTextBodyContains($email, 'This is my feedback message for email test.');
    }

    public function testFeedbackWithEmptyMessageFails(): void
    {
        $user = UserFactory::createOne();

        $this->createAuthenticatedClient($user)->request('POST', '/api/feedback', [
            'headers' => ['Accept' => 'application/json'],
            'json' => ['message' => ''],
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testFeedbackWithTooShortMessageFails(): void
    {
        $user = UserFactory::createOne();

        $this->createAuthenticatedClient($user)->request('POST', '/api/feedback', [
            'headers' => ['Accept' => 'application/json'],
            'json' => ['message' => 'Short'],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains([
            'violations' => [
                [
                    'propertyPath' => 'message',
                ],
            ],
        ]);
    }

    public function testFeedbackWithMissingMessageFails(): void
    {
        $user = UserFactory::createOne();

        $this->createAuthenticatedClient($user)->request('POST', '/api/feedback', [
            'headers' => ['Accept' => 'application/json'],
            'json' => [],
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testAMemberSendsFiveMessagesAnHourAtMost(): void
    {
        $client = $this->createAuthenticatedClient(UserFactory::createOne());
        // The limiter counts in memory, with the kernel
        $client->disableReboot();

        foreach (range(1, 5) as $i) {
            $client->request('POST', '/api/feedback', [
                'headers' => ['Accept' => 'application/json'],
                'json' => ['message' => \sprintf('Feedback message number %d about the site.', $i)],
            ]);
            self::assertResponseIsSuccessful();
        }

        $client->request('POST', '/api/feedback', [
            'headers' => ['Accept' => 'application/json'],
            'json' => ['message' => 'One feedback message too many about the site.'],
        ]);

        self::assertResponseStatusCodeSame(429);
    }

    private function createAuthenticatedClient(UserInterface $user): Client
    {
        $client = self::createClient();
        $client->loginUser($user);

        return $client;
    }
}
