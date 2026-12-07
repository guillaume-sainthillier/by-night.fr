<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Enum;

use App\Utils\TagName;

/**
 * What an event is: a short list, where the tags were a category per source spelling (1,235 of them in production on
 * 2026-12-04, "En ville" and "66" among them, while 229 had events to come and 30 covered 85% of those). Drawn from
 * production's most used category names, in the order the lists show them.
 *
 * An enum rather than an entity: the list moves a few times a year, and every category is code anyway (the pages'
 * route requirement, its icon's SVG, its schema.org type, its words); the tags mapped to it change daily, and are kept
 * in the database (Tag::$category), chosen in the back office.
 *
 * It is to replace the five agenda types (AgendaType), whose pages keep their URLs (/{location}/agenda/sortir/{slug}):
 * the first five cases bear their slugs, labels, icons and words. Stage 1: the tags are mapped; the events, the pages
 * and the classifier still read the tags and AgendaType.
 */
enum Category: string
{
    case Concert = 'concert';
    case Show = 'spectacle';
    case Exhibition = 'exposition';
    case Family = 'famille';
    case Student = 'etudiant';
    case Theatre = 'theatre';
    case Comedy = 'humour';
    case Dance = 'danse';
    case Circus = 'cirque';
    case Cinema = 'cinema';
    case Party = 'soiree';
    case Festival = 'festival';
    case Talk = 'conference';
    case Literature = 'litterature';
    case Workshop = 'atelier';
    case Visit = 'visite';
    case Nature = 'nature';
    case Sport = 'sport';
    case Market = 'marche';
    case Fair = 'salon';
    case Celebration = 'fete';
    case Food = 'gastronomie';

    /**
     * The category a member names: its name, its page's name or its slug, whatever the case, accents, plural or small
     * words ("theatre", "Concerts", "sorties en famille").
     */
    public static function fromName(string $name): ?self
    {
        $key = TagName::key($name);
        foreach (self::cases() as $category) {
            foreach ([$category->getName(), $category->getLabel(), $category->getSlug()] as $spelling) {
                if (TagName::key($spelling) === $key) {
                    return $category;
                }
            }
        }

        return null;
    }

    /**
     * The name of one event of the category: "Concert".
     */
    public function getName(): string
    {
        return match ($this) {
            self::Concert => 'Concert',
            self::Show => 'Spectacle',
            self::Exhibition => 'Exposition',
            self::Family => 'Sortie en famille',
            self::Student => 'Soirée étudiante',
            self::Theatre => 'Théâtre',
            self::Comedy => 'Humour',
            self::Dance => 'Danse',
            self::Circus => 'Cirque',
            self::Cinema => 'Cinéma',
            self::Party => 'Soirée',
            self::Festival => 'Festival',
            self::Talk => 'Conférence',
            self::Literature => 'Lecture',
            self::Workshop => 'Atelier',
            self::Visit => 'Visite',
            self::Nature => 'Nature',
            self::Sport => 'Sport',
            self::Market => 'Marché',
            self::Fair => 'Salon',
            self::Celebration => 'Fête',
            self::Food => 'Gastronomie',
        };
    }

    /**
     * The name of its page: "Concerts", "Sorties en famille" (AgendaType::getLabel() for the first five).
     */
    public function getLabel(): string
    {
        return match ($this) {
            self::Concert => 'Concerts',
            self::Show => 'Spectacles',
            self::Exhibition => 'Expositions',
            self::Family => 'Sorties en famille',
            self::Student => 'Soirées étudiantes',
            self::Theatre => 'Théâtre',
            self::Comedy => 'Humour',
            self::Dance => 'Danse',
            self::Circus => 'Cirque et arts de la rue',
            self::Cinema => 'Cinéma',
            self::Party => 'Soirées et clubbing',
            self::Festival => 'Festivals',
            self::Talk => 'Conférences et rencontres',
            self::Literature => 'Lectures et littérature',
            self::Workshop => 'Ateliers et stages',
            self::Visit => 'Visites et patrimoine',
            self::Nature => 'Nature et randonnées',
            self::Sport => 'Sport',
            self::Market => 'Marchés et brocantes',
            self::Fair => 'Salons et foires',
            self::Celebration => 'Fêtes et traditions',
            self::Food => 'Gastronomie et vins',
        };
    }

    /**
     * Its pages' segment: /toulouse/agenda/sortir/concert.
     */
    public function getSlug(): string
    {
        return $this->value;
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::Concert => 'lucide:music',
            self::Show => 'lucide:drama',
            self::Exhibition => 'lucide:landmark',
            self::Family => 'lucide:baby',
            self::Student => 'lucide:party-popper',
            self::Theatre => 'lucide:theater',
            self::Comedy => 'lucide:laugh',
            self::Dance => 'lucide:footprints',
            self::Circus => 'lucide:tent',
            self::Cinema => 'lucide:clapperboard',
            self::Party => 'lucide:disc-3',
            self::Festival => 'lucide:sparkles',
            self::Talk => 'lucide:mic',
            self::Literature => 'lucide:book-open',
            self::Workshop => 'lucide:palette',
            self::Visit => 'lucide:map',
            self::Nature => 'lucide:trees',
            self::Sport => 'lucide:trophy',
            self::Market => 'lucide:shopping-basket',
            self::Fair => 'lucide:store',
            self::Celebration => 'lucide:cake',
            self::Food => 'lucide:utensils',
        };
    }

    /**
     * Among the shortcuts of the header's menu: the five agenda types for now.
     */
    public function isInMenu(): bool
    {
        return \in_array($this, [self::Concert, self::Show, self::Exhibition, self::Family, self::Student], true);
    }

    /**
     * The schema.org type of its events, the Event subtypes Google reads; Event when none fits.
     */
    public function getSchemaType(): string
    {
        return match ($this) {
            self::Concert => 'MusicEvent',
            self::Show, self::Theatre, self::Circus => 'TheaterEvent',
            self::Exhibition => 'ExhibitionEvent',
            self::Family => 'ChildrensEvent',
            self::Student, self::Party => 'SocialEvent',
            self::Comedy => 'ComedyEvent',
            self::Dance => 'DanceEvent',
            self::Cinema => 'ScreeningEvent',
            self::Festival => 'Festival',
            self::Talk, self::Workshop => 'EducationEvent',
            self::Literature => 'LiteraryEvent',
            self::Sport => 'SportsEvent',
            self::Market => 'SaleEvent',
            self::Food => 'FoodEvent',
            self::Visit, self::Nature, self::Fair, self::Celebration => 'Event',
        };
    }

    /**
     * The words that tell an event of the category from its name and description, for the events no source gives a
     * category (AgendaType::getTerms() for the first five, unchanged).
     *
     * @return list<string>
     */
    public function getTerms(): array
    {
        return match ($this) {
            self::Concert => ['concert', 'musique', 'artiste'],
            self::Show => ['spectacle', 'exposition', 'théâtre', 'comédie'],
            self::Exhibition => ['exposition', 'salon'],
            self::Family => ['famille', 'enfants'],
            self::Student => ['soirée', 'étudiant', 'bar', 'discothèque', 'boîte de nuit', 'after work'],
            self::Theatre => ['théâtre'],
            self::Comedy => ['humour', 'one man show', 'stand-up'],
            self::Dance => ['danse', 'bal'],
            self::Circus => ['cirque', 'arts de la rue'],
            self::Cinema => ['cinéma', 'projection', 'film'],
            self::Party => ['soirée', 'clubbing', 'dj'],
            self::Festival => ['festival'],
            self::Talk => ['conférence', 'rencontre', 'débat'],
            self::Literature => ['lecture', 'littérature', 'conte'],
            self::Workshop => ['atelier', 'stage', 'cours'],
            self::Visit => ['visite', 'patrimoine'],
            self::Nature => ['randonnée', 'nature', 'balade'],
            self::Sport => ['sport', 'course', 'tournoi'],
            self::Market => ['marché', 'brocante', 'vide-grenier'],
            self::Fair => ['salon', 'foire'],
            self::Celebration => ['fête', 'carnaval', 'noël'],
            self::Food => ['gastronomie', 'dégustation', 'vin'],
        };
    }
}
