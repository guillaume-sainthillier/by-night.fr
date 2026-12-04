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
 * The sortable columns of an organizer's list of events (/espace-perso/organisateurs/{publisher}/evenements), the
 * `?sort=` of its URL; a publisher may keep one as its list's order (Publisher::$eventListSort). Without one, the
 * events created last come first.
 */
enum EventListSort: string
{
    case Name = 'name';
    case Place = 'place';
    case City = 'city';
    case Date = 'date';
    case CreatedAt = 'created';

    public const self DEFAULT = self::CreatedAt;

    public function getLabel(): string
    {
        return match ($this) {
            self::Name => 'Nom',
            self::Place => 'Lieu',
            self::City => 'Ville',
            self::Date => 'Date',
            self::CreatedAt => 'Création',
        };
    }

    /**
     * The DQL of the column, on the alias "e" of the event.
     */
    public function getExpression(): string
    {
        return match ($this) {
            self::Name => 'e.name',
            self::Place => 'e.placeName',
            self::City => 'e.placeCity',
            self::Date => 'e.startDate',
            // The ids follow the creations, and are indexed
            self::CreatedAt => 'e.id',
        };
    }

    /**
     * The order of a first click on the column: the dates in the calendar's order, the creations the last first.
     */
    public function getFirstOrder(): SortOrder
    {
        return self::CreatedAt === $this ? SortOrder::Desc : SortOrder::Asc;
    }

    /**
     * What the list is sorted by, in words: "Date (ordre chronologique)".
     */
    public function describe(SortOrder $order): string
    {
        $direction = match ($this) {
            self::Date => SortOrder::Asc === $order ? 'ordre chronologique' : 'les plus lointaines d\'abord',
            self::CreatedAt => SortOrder::Asc === $order ? 'les plus anciens d\'abord' : 'les derniers créés d\'abord',
            default => SortOrder::Asc === $order ? 'de A à Z' : 'de Z à A',
        };

        return \sprintf('%s (%s)', $this->getLabel(), $direction);
    }
}
