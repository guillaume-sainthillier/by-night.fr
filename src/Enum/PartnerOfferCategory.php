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
 * What a partner offer sells, which picks its icon and its label on the pages (PartnerOffer::$category).
 */
enum PartnerOfferCategory: string
{
    case Attraction = 'attraction';
    case Cruise = 'cruise';
    case Tour = 'tour';
    case Museum = 'museum';
    case Restaurant = 'restaurant';
    case Activity = 'activity';

    public function getLabel(): string
    {
        return match ($this) {
            self::Attraction => 'Parc & attraction',
            self::Cruise => 'Croisière',
            self::Tour => 'Visite',
            self::Museum => 'Musée & aquarium',
            self::Restaurant => 'Restaurant',
            self::Activity => 'Activité',
        };
    }

    public function getIcon(): string
    {
        return 'lucide:' . match ($this) {
            self::Attraction => 'ferris-wheel',
            self::Cruise => 'ship',
            self::Tour => 'bus',
            self::Museum => 'landmark',
            self::Restaurant => 'utensils',
            self::Activity => 'ticket',
        };
    }
}
