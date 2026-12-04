<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Logs out a session opened before the member's sessions were revoked (User::$sessionsRevokedAt, when their 2FA is
 * reset): a session's creation time is stamped again at each login (the session is migrated), so any session older
 * than the revocation was logged in before it. After the firewall, which loaded the member afresh.
 */
final readonly class RevokedSessionListener
{
    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // A visitor without a session is never looked at (their page stays shared by the CDN), nor a stateless route (the
        // API reads no session)
        if (!$event->isMainRequest() || !$request->hasPreviousSession() || $request->attributes->getBoolean('_stateless')) {
            return;
        }

        $user = $this->security->getUser();
        $revokedAt = $user instanceof User ? $user->getSessionsRevokedAt() : null;
        if (null === $revokedAt || $request->getSession()->getMetadataBag()->getCreated() >= $revokedAt->getTimestamp()) {
            return;
        }

        // An administrator impersonating the member keeps their own session
        if ($this->security->isGranted('IS_IMPERSONATOR')) {
            return;
        }

        $event->setResponse($this->security->logout(false) ?? new RedirectResponse($this->urlGenerator->generate('app_login')));
    }
}
