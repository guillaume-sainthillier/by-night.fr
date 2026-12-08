<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Factory;

use App\Entity\PartnerOffer;
use App\Enum\AffiliateNetwork;
use App\Enum\PartnerOfferCategory;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<PartnerOffer>
 */
final class PartnerOfferFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return PartnerOffer::class;
    }

    protected function defaults(): array
    {
        return [
            'name' => self::faker()->unique()->company(),
            'pitch' => self::faker()->sentence(),
            'network' => AffiliateNetwork::Kwanko,
            'url' => 'https://action.metaffiliation.com/trk.php?mclic=' . self::faker()->unique()->bothify('P######??'),
            'category' => PartnerOfferCategory::Attraction,
        ];
    }
}
