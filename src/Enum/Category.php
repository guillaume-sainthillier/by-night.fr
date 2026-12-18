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
 * Its pages are the agenda's /{location}/agenda/sortir/{slug}, the URLs of the five agenda types it replaced (the first
 * five cases bear their slugs, labels, icons and words); two of them, Famille and Étudiant, also list their audience's
 * events (Audience), an event having one category.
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
     * The names of the categories, in their order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn (self $category): string => $category->getName(), self::cases());
    }

    /**
     * The categories by their name, in their order: the choices of a list.
     *
     * @return array<string, self>
     */
    public static function choicesByName(): array
    {
        return array_combine(self::names(), self::cases());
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
     * The name of its page: "Concerts", "Sorties en famille", as the agenda types named the first five.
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
     * Its page names the events of its audience too: a family concert is a Concert, and on the page of the outings for
     * families.
     */
    public function getAudience(): ?Audience
    {
        return match ($this) {
            self::Family => Audience::Family,
            self::Student => Audience::Student,
            default => null,
        };
    }

    /**
     * The category a query string names ("?type=concert"): its value, or the value of the agenda type it replaced
     * ("show"), which the links of the venue and tag pages carried.
     */
    public static function fromQuery(string $value): ?self
    {
        return self::tryFrom($value) ?? match ($value) {
            'show' => self::Show,
            'exhibition' => self::Exhibition,
            'family' => self::Family,
            'student' => self::Student,
            default => null,
        };
    }

    /**
     * Among the shortcuts of the header's menu, the location's introduction and the footer: the eight with the most
     * events to come in production (2026-12-07), in that order (getMenu()).
     */
    public function isInMenu(): bool
    {
        return \in_array($this, self::getMenu(), true);
    }

    /**
     * @return list<self> the categories of the menu, the busiest first
     */
    public static function getMenu(): array
    {
        return [self::Concert, self::Show, self::Market, self::Workshop, self::Theatre, self::Exhibition, self::Sport, self::Nature];
    }

    /**
     * What its page lists, in a sentence: the introduction of a location shows it under the category's name.
     */
    public function getDescription(): string
    {
        return match ($this) {
            self::Concert => 'Scènes rock, jazz clubs, DJ sets, récitals et concerts acoustiques.',
            self::Show => 'Comédies musicales, cabarets, magie et spectacles jeune public.',
            self::Exhibition => 'Galeries, musées, rétrospectives photo et vernissages.',
            self::Family => 'Spectacles jeune public, ateliers, parcs et balades pour tous les âges.',
            self::Student => 'Afterworks, soirées étudiantes, bars et nuits en discothèque.',
            self::Theatre => 'Pièces classiques et contemporaines, boulevard et improvisation.',
            self::Comedy => 'One-man-shows, stand-up et plateaux d’humoristes.',
            self::Dance => 'Ballets, danse contemporaine, bals et soirées dansantes.',
            self::Circus => 'Chapiteaux, acrobates, jongleurs et spectacles de rue.',
            self::Cinema => 'Projections, avant-premières, ciné-clubs et festivals de films.',
            self::Party => 'Clubs, DJ sets, soirées à thème et nuits blanches.',
            self::Festival => 'Festivals de musique, de théâtre, de cinéma et de rue.',
            self::Talk => 'Conférences, débats, rencontres et tables rondes.',
            self::Literature => 'Lectures, contes, rencontres d’auteurs et salons du livre.',
            self::Workshop => 'Ateliers créatifs, stages, cours et initiations.',
            self::Visit => 'Visites guidées, patrimoine, monuments et journées portes ouvertes.',
            self::Nature => 'Randonnées, balades nature, sorties botaniques et observation.',
            self::Sport => 'Courses, tournois, matchs et initiations sportives.',
            self::Market => 'Marchés de producteurs, brocantes, vide-greniers et marchés de Noël.',
            self::Fair => 'Salons, foires et forums professionnels ou grand public.',
            self::Celebration => 'Fêtes de village, carnavals, feux d’artifice et traditions.',
            self::Food => 'Dégustations, repas gastronomiques, vins et produits du terroir.',
        };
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
     * The words an event's name, type or tags name it by, for the events whose tags are mapped to no category
     * (CategoryGuesser): whole words, whatever the case, accents or plural. Only the words that say what the event is:
     * "tournée" names a concert as well as a play, "noël" a market as well as a concert, and a venue ("Théâtre des
     * Champs-Élysées") is left out of the name it is written in.
     *
     * @return list<string>
     */
    public function getKeywords(): array
    {
        return match ($this) {
            self::Concert => ['concert', 'récital', 'jazz', 'rock', 'rap', 'électro', 'chorale', 'chœur', 'orchestre', 'symphonique', 'symphonie', 'philharmonique', 'quatuor', 'opéra', 'musique classique', 'blues', 'reggae', 'metal', 'gospel', 'fanfare', 'big band', 'fest noz', 'tribute'],
            self::Show => ['spectacle', 'comédie musicale', 'music-hall', 'cabaret', 'magie', 'magicien', 'mentaliste', 'hypnose', 'hypnotiseur', 'marionnette'],
            self::Exhibition => ['exposition', 'expo', 'vernissage', 'rétrospective', 'biennale'],
            self::Family => ['jeune public', 'en famille', 'enfant', 'parent-enfant', 'tout-petit', 'kids'],
            self::Student => ['étudiant', 'étudiante', 'erasmus', 'afterwork', 'after work'],
            self::Theatre => ['théâtre', 'pièce', 'comédie', 'tragédie', 'vaudeville', 'impro', 'improvisation'],
            self::Comedy => ['humour', 'humoriste', 'one man show', 'one woman show', 'stand-up', 'comedy', 'seul en scène', 'seule en scène'],
            self::Dance => ['danse', 'ballet', 'bal', 'tango', 'salsa', 'flamenco', 'bachata', 'kizomba', 'milonga', 'chorégraphique'],
            self::Circus => ['cirque', 'circassien', 'acrobate', 'acrobatie', 'arts de la rue', 'jonglerie', 'trapèze', 'clown'],
            self::Cinema => ['cinéma', 'ciné', 'projection', 'film', 'court-métrage', 'documentaire', 'avant-première', 'ciné-club'],
            self::Party => ['soirée', 'clubbing', 'dj', 'techno', 'karaoké', 'blind test', 'apéro', 'party', 'fiesta'],
            self::Festival => ['festival'],
            self::Talk => ['conférence', 'débat', 'table ronde', 'colloque', 'café philo', 'causerie', 'ciné-débat'],
            self::Literature => ['lecture', 'littérature', 'conte', 'poésie', 'dédicace', 'salon du livre', 'heure du conte', 'slam', 'club de lecture'],
            self::Workshop => ['atelier', 'stage', 'cours', 'initiation', 'masterclass', 'workshop'],
            self::Visit => ['visite', 'patrimoine', 'visite guidée'],
            self::Nature => ['randonnée', 'rando', 'balade', 'nature', 'sortie nature', 'ornithologique', 'sentier'],
            self::Sport => ['sport', 'match', 'trail', 'marathon', 'semi-marathon', 'tournoi', 'football', 'foot', 'rugby', 'basket', 'basketball', 'handball', 'tennis', 'yoga', 'volley', 'volley-ball', 'boxe', 'judo', 'golf', 'natation', 'cyclisme', 'course à pied'],
            self::Market => ['marché', 'brocante', 'vide-grenier', 'vide-dressing', 'braderie', 'puces', 'bourse aux', 'marché de noël'],
            self::Fair => ['salon', 'foire', 'forum', 'convention', 'job dating'],
            self::Celebration => ['fête', 'carnaval', "feu d'artifice", 'réveillon', 'halloween', 'kermesse', 'guinguette', 'feria', 'festivités'],
            self::Food => ['dégustation', 'gastronomie', 'gastronomique', 'œnologie', 'vin', 'brunch', 'cuisine', 'bière', 'food', 'chocolat', 'fromage', 'truffe', 'vendanges'],
        };
    }

    /**
     * The occasions an event celebrates, whatever its kind ("Concert de Noël", "Marché de Noël", "Atelier cartes de
     * Noël"): they give this category only to an event none of the keywords name (CategoryGuesser). As a keyword,
     * "noël" would have taken 2,100 of production's events to come from their category (2026-12-08), the tag "Noël"
     * the sources set on them outweighing their name.
     *
     * @return list<string>
     */
    public function getOccasionKeywords(): array
    {
        return match ($this) {
            self::Celebration => ['noël', 'nouvel an', 'saint-sylvestre'],
            default => [],
        };
    }
}
