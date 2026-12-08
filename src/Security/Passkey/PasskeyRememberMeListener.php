<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\Passkey;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Webauthn\Bundle\Security\Http\Authenticator\Passport\Credentials\WebauthnCredentials;

/**
 * Remembers the members who log in with a passkey, as the login form ("Se souvenir de moi", checked) and the social
 * networks do: passkeyLogin() of @silarhi/app-js posts the credential alone, without _remember_me, so the badge the
 * webauthn authenticator gives stayed off and the session alone, gone after 24 minutes idle, kept the member in
 */
final class PasskeyRememberMeListener
{
    #[AsEventListener]
    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(WebauthnCredentials::class)) {
            return;
        }

        $passport->getBadge(RememberMeBadge::class)?->enable();
    }
}
