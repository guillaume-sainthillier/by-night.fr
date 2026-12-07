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
 * Who an outing is for, across its categories: a family concert is a Concert, and among the outings for families. The
 * agenda types were five pages (concert, spectacle, exposition, famille, etudiant); the categories (Category) took the
 * first three, and these two stay audiences, found each night by full text (app:events:classify-agenda-types) and
 * stored in Event::$agendaTypes. Their pages are their category's (/{location}/agenda/sortir/famille), which lists the
 * events of both (Category::getAudience()).
 */
enum Audience: string
{
    case Family = 'family';
    case Student = 'student';

    /**
     * The category whose page lists the audience's events.
     */
    public function getCategory(): Category
    {
        return match ($this) {
            self::Family => Category::Family,
            self::Student => Category::Student,
        };
    }

    /**
     * The words that find its events, as a full-text search.
     *
     * @return list<string>
     */
    public function getTerms(): array
    {
        return match ($this) {
            self::Family => ['famille', 'enfants'],
            self::Student => ['soirée', 'étudiant', 'bar', 'discothèque', 'boîte de nuit', 'after work'],
        };
    }
}
