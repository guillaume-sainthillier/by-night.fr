<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\TwoFactor;

use App\Entity\User;
use App\Enum\TwoFactorEvent;
use App\Manager\MailerManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tells a member every change of their second factors by e-mail (when, from which address and browser, where to undo
 * it, and what to do if it was not them), and records it in the security log: the event, never a secret
 */
final readonly class TwoFactorNotifier
{
    public function __construct(
        private MailerManager $mailerManager,
        private RequestStack $requestStack,
        private ClockInterface $clock,
        private LoggerInterface $securityLogger,
    ) {
    }

    /**
     * @param array<string, scalar|null> $details what the e-mail names: the passkey ("name"), the codes left
     *                                            ("remaining")
     */
    public function notify(User $user, TwoFactorEvent $event, array $details = []): void
    {
        $request = $this->requestStack->getMainRequest();
        $ip = $request?->getClientIp();
        $browser = self::describeBrowser($request?->headers->get('User-Agent'));

        $this->securityLogger->info('Second factor changed: {event}', [
            'event' => $event->value,
            'user_id' => $user->getId(),
            'ip' => $ip,
            ...$details,
        ]);

        // A member a social network logged in without an address has nowhere to receive it
        if (null === $user->getEmail()) {
            return;
        }

        $this->mailerManager->sendTwoFactorChange($user, $event, [
            'at' => $this->clock->now(),
            'ip' => $ip,
            'browser' => $browser,
            ...$details,
        ]);
    }

    /**
     * "Firefox sur Windows": the browser and its system as the member knows them, null when the User-Agent names none
     */
    private static function describeBrowser(?string $userAgent): ?string
    {
        if (null === $userAgent || '' === $userAgent) {
            return null;
        }

        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/'), str_contains($userAgent, 'FxiOS/') => 'Firefox',
            str_contains($userAgent, 'Chrome/'), str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => null,
        };
        $system = match (true) {
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS X') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };

        if (null === $browser) {
            return mb_substr($userAgent, 0, 120);
        }

        return null === $system ? $browser : \sprintf('%s sur %s', $browser, $system);
    }
}
