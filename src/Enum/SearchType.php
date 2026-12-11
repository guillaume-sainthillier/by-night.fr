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
 * What /recherche keeps to ("?type="), each a list of the page (App\Controller\SearchController): none searches the
 * whole site.
 */
enum SearchType: string
{
    case Events = 'evenements';
    case Places = 'lieux';
    case Members = 'membres';

    /**
     * Its list on the page, a variable of its templates and the end of its own template's name
     * (search/content-<list>.html.twig).
     */
    public function getList(): string
    {
        return match ($this) {
            self::Events => 'events',
            self::Places => 'places',
            self::Members => 'users',
        };
    }

    /**
     * Its name in the breadcrumb.
     */
    public function getName(): string
    {
        return match ($this) {
            self::Events => 'Événements',
            self::Places => 'Lieux',
            self::Members => 'Membres',
        };
    }

    /**
     * Its choice in the search form.
     */
    public function getLabel(): string
    {
        return match ($this) {
            self::Events => 'Les événements',
            self::Places => 'Les lieux',
            self::Members => 'Les membres',
        };
    }

    public function getPageTitle(): string
    {
        return match ($this) {
            self::Events => 'Rechercher des événements',
            self::Places => 'Rechercher des lieux',
            self::Members => 'Rechercher des membres',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Events => 'Trouvez des concerts, spectacles, expos et sorties près de chez vous.',
            self::Places => 'Trouvez une salle, un bar ou un lieu de sortie et son agenda.',
            self::Members => 'Retrouvez les membres de la communauté By Night et découvrez leurs sorties favorites.',
        };
    }

    /**
     * How many it found, as an ICU message of "count".
     */
    public function getResultMessage(): string
    {
        return match ($this) {
            self::Events => '{count, plural, =0 {Aucune sortie trouvée} one {# sortie trouvée} other {# sorties trouvées}}',
            self::Places => '{count, plural, =0 {Aucun lieu trouvé} one {# lieu trouvé} other {# lieux trouvés}}',
            self::Members => '{count, plural, =0 {Aucun membre trouvé} one {# membre trouvé} other {# membres trouvés}}',
        };
    }
}
