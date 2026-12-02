<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\Passkey;

use App\Entity\WebauthnKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Webauthn\Bundle\Security\Http\Authenticator\Passport\Credentials\WebauthnCredentials;

/**
 * The last use of the passkey a member logged in with, without password: its credentials carry the managed passkey,
 * whose signature counter the check already set. As the second factor, App\Security\TwoFactor\PasskeyAuthenticator does
 */
final readonly class PasskeyLastUsedListener
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[AsEventListener]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        $credentials = $passport->getBadge(WebauthnCredentials::class);
        if (!$credentials instanceof WebauthnCredentials) {
            return;
        }

        $key = $credentials->getPublicKeyCredentialSource();
        if (!$key instanceof WebauthnKey) {
            return;
        }

        $key->markAsUsed();
        $this->entityManager->flush();
    }
}
