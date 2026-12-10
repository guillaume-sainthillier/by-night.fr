<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security;

use DateInterval;

/**
 * How long the signed unsubscribe link of an e-mail works: a year, so that an old e-mail still unsubscribes. Symfony
 * 8.2 deprecates signing a URL without an expiration.
 */
final class UnsubscribeLink
{
    public const string LIFETIME = 'P1Y';

    public static function expiration(): DateInterval
    {
        return new DateInterval(self::LIFETIME);
    }
}
