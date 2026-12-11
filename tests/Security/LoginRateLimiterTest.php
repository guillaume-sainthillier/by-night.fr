<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Security;

use App\Security\LoginRateLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

final class LoginRateLimiterTest extends TestCase
{
    private LoginRateLimiter $limiter;

    protected function setUp(): void
    {
        $storage = new InMemoryStorage();
        $this->limiter = new LoginRateLimiter(
            new RateLimiterFactory(['id' => 'login', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'], $storage),
            new RateLimiterFactory(['id' => 'login_ip', 'policy' => 'fixed_window', 'limit' => 30, 'interval' => '15 minutes'], $storage),
            'secret',
        );
    }

    public function testAnAccountIsLimitedFromAnyAddress(): void
    {
        foreach (range(1, 5) as $i) {
            self::assertTrue($this->limiter->consume($this->login('anna@example.org', '203.0.113.' . $i))->isAccepted());
        }

        self::assertFalse($this->limiter->consume($this->login('Anna@example.org', '198.51.100.1'))->isAccepted());
    }

    public function testAnAddressIsLimitedWhicheverAccountsItTries(): void
    {
        foreach (range(1, 30) as $i) {
            self::assertTrue($this->limiter->consume($this->login(\sprintf('member%d@example.org', $i), '203.0.113.7'))->isAccepted());
        }

        self::assertFalse($this->limiter->consume($this->login('member31@example.org', '203.0.113.7'))->isAccepted());
        self::assertTrue($this->limiter->consume($this->login('member31@example.org', '203.0.113.8'))->isAccepted());
    }

    public function testAnIpv6AddressCountsByItsNetwork(): void
    {
        foreach (range(1, 30) as $i) {
            $this->limiter->consume($this->login(\sprintf('member%d@example.org', $i), \sprintf('2001:db8:1:2::%x', $i)));
        }

        self::assertFalse($this->limiter->consume($this->login('member31@example.org', '2001:db8:1:2:ffff::1'))->isAccepted());
        self::assertTrue($this->limiter->consume($this->login('member31@example.org', '2001:db8:1:3::1'))->isAccepted());
    }

    public function testALoginThatSucceedsGivesBackItsTokenButNotTheFailures(): void
    {
        foreach (range(1, 29) as $i) {
            $this->limiter->consume($this->login(\sprintf('member%d@example.org', $i), '203.0.113.7'));
        }

        $success = $this->login('own@example.org', '203.0.113.7');
        $this->limiter->consume($success);
        $this->limiter->reset($success);

        self::assertTrue($this->limiter->consume($this->login('member30@example.org', '203.0.113.7'))->isAccepted());
        self::assertFalse($this->limiter->consume($this->login('member31@example.org', '203.0.113.7'))->isAccepted());
    }

    private function login(string $email, string $ip): Request
    {
        $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $email);

        return $request;
    }
}
