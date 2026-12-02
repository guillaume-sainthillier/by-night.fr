<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Security\TwoFactor;

use LogicException;
use OTPHP\TOTP;

/**
 * The codes of an authenticator app for the tests that log in more than once: a code the login accepted is refused for
 * a minute (code_reuse_cache), so each login takes one not used yet among those the leeway accepts (15 s before and
 * after now: two steps at least)
 */
final class TotpCodes
{
    /** @var array<string, true> */
    private static array $used = [];

    public static function next(string $secret): string
    {
        $totp = TOTP::createFromSecret($secret);
        foreach ([0, -15, 15] as $offset) {
            $code = $totp->at(time() + $offset);
            if (!isset(self::$used[$secret . $code])) {
                self::$used[$secret . $code] = true;

                return $code;
            }
        }

        throw new LogicException('Every code the leeway accepts has already been used: log in fewer times a minute.');
    }
}
