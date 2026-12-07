<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Enum;

/**
 * The affiliate platform a partner offer's link goes through (PartnerOffer::$network).
 */
enum AffiliateNetwork: string
{
    case Awin = 'awin';
    case Kwanko = 'kwanko';
    case Impact = 'impact';

    public function getLabel(): string
    {
        return match ($this) {
            self::Awin => 'Awin',
            self::Kwanko => 'Kwanko',
            self::Impact => 'Impact',
        };
    }

    /**
     * The query parameter of its tracked links naming the page to land on (its deeplinks): Kwanko's trk.php
     * "redir", Awin's cread.php "ued", Impact's "u".
     */
    public function getDeeplinkParameter(): string
    {
        return match ($this) {
            self::Awin => 'ued',
            self::Kwanko => 'redir',
            self::Impact => 'u',
        };
    }
}
