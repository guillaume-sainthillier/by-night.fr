<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Throwable;

/**
 * Answers a script's request (`X-Requested-With`, which assets/js/utils/http.ts sends) that needs a login the member no
 * longer has (their session expired, they logged out in another tab) with a 401 `X-Login-Needed`, instead of the
 * redirect to the login page the firewall would start: fetch() follows it and takes the login page for the answer. The
 * scripts then offer to log in again in a new tab, the page kept (assets/js/modules/relogin.ts).
 *
 * Before the firewall's exception listener (priority 1), in the cases it sends to the login: an authentication
 * required, an access denied to a visitor or to a member logged in by the remember-me cookie only.
 */
final readonly class LoginNeededListener
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        // The firewall's, as scheb/2fa decorates it
        #[Autowire(service: 'security.authentication.trust_resolver')]
        private AuthenticationTrustResolverInterface $trustResolver,
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 2)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->getRequest()->isXmlHttpRequest() || !$this->needsLogin($event->getThrowable())) {
            return;
        }

        // The body tells the scripts, which read no header of a failed request (HttpError)
        $event->setResponse(new JsonResponse(['loginNeeded' => true], Response::HTTP_UNAUTHORIZED, ['X-Login-Needed' => '1']));
    }

    private function needsLogin(Throwable $exception): bool
    {
        // The firewall reads the chain the same way: the first security exception decides
        do {
            if ($exception instanceof AuthenticationException) {
                return true;
            }

            if ($exception instanceof AccessDeniedException) {
                return !$this->trustResolver->isFullFledged($this->tokenStorage->getToken());
            }
        } while (null !== $exception = $exception->getPrevious());

        return false;
    }
}
