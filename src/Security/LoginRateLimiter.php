<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security;

use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Counts the login attempts per account (the e-mail or username typed), wherever they come from, and per address,
 * whichever accounts it tries: guessing one member's password from many addresses and trying one password on many
 * accounts are both slowed down. The address is the visitor's (SYMFONY_TRUSTED_PROXIES lists Cloudflare's ranges in
 * production); an IPv6 one counts by its /64 network, which a single client usually holds whole. Keyed by an HMAC,
 * so no login or address is stored as it is.
 */
final class LoginRateLimiter extends AbstractRequestRateLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.login')]
        private readonly RateLimiterFactoryInterface $accountLimiterFactory,
        #[Autowire(service: 'limiter.login_ip')]
        private readonly RateLimiterFactoryInterface $ipLimiterFactory,
        #[Autowire(param: 'kernel.secret')]
        #[SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    /**
     * A login that succeeds starts its account's count over and gives back the token it took from its address: the
     * address keeps counting the failures, so logging in to one's own account now and then does not reopen it.
     */
    public function reset(Request $request): void
    {
        $this->accountLimiter($request)->reset();
        $this->ipLimiter($request)->consume(-1);
    }

    protected function getLimiters(Request $request): array
    {
        return [$this->accountLimiter($request), $this->ipLimiter($request)];
    }

    private function accountLimiter(Request $request): LimiterInterface
    {
        $login = mb_strtolower($request->attributes->getString(SecurityRequestAttributes::LAST_USERNAME));

        return $this->accountLimiterFactory->create(hash_hmac('sha256', $login, $this->secret));
    }

    private function ipLimiter(Request $request): LimiterInterface
    {
        return $this->ipLimiterFactory->create(hash_hmac('sha256', self::network((string) $request->getClientIp()), $this->secret));
    }

    private static function network(string $ip): string
    {
        if (false === filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return $ip;
        }

        $packed = (string) inet_pton($ip);

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
