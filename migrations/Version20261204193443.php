<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The categories of the events (Category), seeded with a first list drawn from production's most used category names
 * (2026-12-04: 229 have events to come, the top 30 cover 85% of them), the tags mapped to them by name where the
 * mapping is plain, and the tags' events to come (Tag::$upcomingEvents, counted by the next app:events:count-upcoming).
 *
 * The first five bear the slugs of the agenda types (AgendaType::getSlug()), whose pages they are to take over, and
 * their words (AgendaType::getTerms()). All of it is edited in the back office afterwards.
 */
final class Version20261204193443 extends AbstractMigration
{
    /**
     * slug => [position, name, page name, in the menu, icon, schema.org type, keywords]
     *
     * @var array<string, array{int, string, string, bool, ?string, ?string, list<string>}>
     */
    private const array CATEGORIES = [
        'concert' => [10, 'Concert', 'Concerts', true, 'lucide:music', 'MusicEvent', ['concert', 'musique', 'artiste']],
        'spectacle' => [20, 'Spectacle', 'Spectacles', true, 'lucide:drama', 'TheaterEvent', ['spectacle', 'exposition', 'théâtre', 'comédie']],
        'exposition' => [30, 'Exposition', 'Expositions', true, 'lucide:landmark', 'ExhibitionEvent', ['exposition', 'salon']],
        'famille' => [40, 'Sortie en famille', 'Sorties en famille', true, 'lucide:baby', 'ChildrensEvent', ['famille', 'enfants']],
        'etudiant' => [50, 'Soirée étudiante', 'Soirées étudiantes', true, 'lucide:party-popper', 'SocialEvent', ['soirée', 'étudiant', 'bar', 'discothèque', 'boîte de nuit', 'after work']],
        'theatre' => [60, 'Théâtre', 'Théâtre', false, null, 'TheaterEvent', ['théâtre']],
        'humour' => [70, 'Humour', 'Humour', false, null, 'ComedyEvent', ['humour', 'one man show', 'stand-up']],
        'danse' => [80, 'Danse', 'Danse', false, null, 'DanceEvent', ['danse', 'bal']],
        'cirque' => [90, 'Cirque', 'Cirque et arts de la rue', false, null, 'TheaterEvent', ['cirque', 'arts de la rue']],
        'cinema' => [100, 'Cinéma', 'Cinéma', false, null, 'ScreeningEvent', ['cinéma', 'projection', 'film']],
        'soiree' => [110, 'Soirée', 'Soirées et clubbing', false, null, 'SocialEvent', ['soirée', 'clubbing', 'dj']],
        'festival' => [120, 'Festival', 'Festivals', false, null, 'Festival', ['festival']],
        'conference' => [130, 'Conférence', 'Conférences et rencontres', false, null, 'EducationEvent', ['conférence', 'rencontre', 'débat']],
        'litterature' => [140, 'Lecture', 'Lectures et littérature', false, null, 'LiteraryEvent', ['lecture', 'littérature', 'conte']],
        'atelier' => [150, 'Atelier', 'Ateliers et stages', false, null, 'EducationEvent', ['atelier', 'stage', 'cours']],
        'visite' => [160, 'Visite', 'Visites et patrimoine', false, null, null, ['visite', 'patrimoine']],
        'nature' => [170, 'Nature', 'Nature et randonnées', false, null, null, ['randonnée', 'nature', 'balade']],
        'sport' => [180, 'Sport', 'Sport', false, null, 'SportsEvent', ['sport', 'course', 'tournoi']],
        'marche' => [190, 'Marché', 'Marchés et brocantes', false, null, 'SaleEvent', ['marché', 'brocante', 'vide-grenier']],
        'salon' => [200, 'Salon', 'Salons et foires', false, null, null, ['salon', 'foire']],
        'fete' => [210, 'Fête', 'Fêtes et traditions', false, null, null, ['fête', 'carnaval', 'noël']],
        'gastronomie' => [220, 'Gastronomie', 'Gastronomie et vins', false, null, 'FoodEvent', ['gastronomie', 'dégustation', 'vin']],
    ];

    /**
     * The tags whose events are plainly of a category, by name (the collation compares them without case nor accents)
     *
     * @var array<string, list<string>>
     */
    private const array TAGS = [
        'concert' => ['Concert', 'Musique', 'Jazz', 'Rock', 'Pop', 'Folk', 'Soul', 'Funk', 'RnB', 'Hip hop', 'Rap', 'Reggae', 'Ragga', 'Blues', 'Jazz - blues', 'Musique classique', 'Musique du monde', 'Musique traditionnelle', 'Musique contemporaine', 'Musique de variété', 'Variété', 'Chanson', 'Chanson française', 'Chant et chorale', 'Opéra', 'Opérette', 'Fanfares', 'Musiques electroniques', 'Electro', 'Metal', 'Punk', 'Pop-Rock', 'Hard Rock', 'Afro', 'Afrobeat', 'Dancehall', 'Fête de la musique'],
        'spectacle' => ['Spectacle', 'Arts du spectacle', 'Spectacle vivant', 'Spectacle musical', 'Comédie musicale'],
        'exposition' => ['Exposition', 'Expos', 'Peintures', 'Peintures, arts graphiques', 'Beaux arts', 'Photographie', 'Art moderne - contemporain', 'Sculpture', 'Arts graphiques', 'Art plastique', 'Exposition - Art contemporain'],
        'famille' => ['Jeune public', 'Enfants', 'Spectacle - Jeune public', 'Théâtre - Jeune public', 'Spectacles Enfant', 'Famille'],
        'etudiant' => ['Etudiant', 'Soirée étudiante'],
        'theatre' => ['Théâtre', 'Théâtre musical', 'Café théâtre', 'Marionnette', "Théâtre d'impro", 'Comédie'],
        'humour' => ['Humour', 'One man show', 'One woman show', 'Stand-up', 'Rire', 'Seul en scène'],
        'danse' => ['Danse', 'Bal', 'Tango', 'Soirée dansante'],
        'cirque' => ['Cirque', 'Arts de rue'],
        'cinema' => ['Cinéma', 'Court-métrage'],
        'soiree' => ['Soirée', 'Soirée clubbing', 'Clubbing', 'After Work', 'House', 'Techno', 'Disco', 'Deep house', 'Soirée à thème', 'Tech House', 'Trance'],
        'festival' => ['Festival'],
        'conference' => ['Conférence', 'Rencontres', 'Débat', 'Dédicace', 'Sciences et techniques', 'Histoire'],
        'litterature' => ['Littérature', 'Lecture', 'Conte', 'Livres'],
        'atelier' => ['Atelier', 'Stage', 'Atelier créatif', 'Arts créatifs'],
        'visite' => ['Visites guidées', 'Visite', 'Architecture et patrimoine', 'Journées du patrimoine', 'Portes ouvertes'],
        'nature' => ['Environnement et nature', 'Randonnée', 'Pédestre', 'Faune - flore', 'Plante et fleur', 'Vélo'],
        'sport' => ['Sport', 'Course à pied', 'Multisport', 'Equitation', 'Nautisme', 'Sport mécanique', 'Sport aérien'],
        'marche' => ['Marché', 'Marché de Noël', 'Brocante', 'Vide-grenier', 'Vide dressing', 'Marché de créateurs'],
        'salon' => ['Salon', 'Foires & salons'],
        'fete' => ['Fête', 'Noël', 'Halloween', 'Carnaval', "Feu d'artifice", 'Fête de la Saint Nicolas', 'Arts et traditions populaires'],
        'gastronomie' => ['Gastronomie', 'Oenologie, vin', 'Vin', 'Dégustation', 'Brunch', 'Bière'],
    ];

    public function getDescription(): string
    {
        return 'Add the categories of the events, seeded, and the tags mapped to them';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE category (name VARCHAR(64) NOT NULL, plural_name VARCHAR(64) NOT NULL, slug VARCHAR(64) NOT NULL, position SMALLINT DEFAULT 0 NOT NULL, in_menu TINYINT DEFAULT 0 NOT NULL, icon VARCHAR(64) DEFAULT NULL, schema_type VARCHAR(32) DEFAULT NULL, keywords JSON NOT NULL, id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX category_name_unique (name), UNIQUE INDEX category_slug_unique (slug), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE tag ADD upcoming_events INT DEFAULT 0 NOT NULL, ADD category_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE tag ADD CONSTRAINT FK_389B78312469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX tag_upcoming_idx ON tag (upcoming_events)');
        $this->addSql('CREATE INDEX IDX_389B78312469DE2 ON tag (category_id)');

        foreach (self::CATEGORIES as $slug => [$position, $name, $pluralName, $inMenu, $icon, $schemaType, $keywords]) {
            $this->addSql(
                'INSERT INTO category (name, plural_name, slug, position, in_menu, icon, schema_type, keywords, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
                [$name, $pluralName, $slug, $position, $inMenu ? 1 : 0, $icon, $schemaType, json_encode($keywords, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)],
            );
        }

        foreach (self::TAGS as $slug => $names) {
            $this->addSql(
                \sprintf('UPDATE tag SET category_id = (SELECT id FROM category WHERE slug = ?) WHERE name IN (%s)', implode(', ', array_fill(0, \count($names), '?'))),
                [$slug, ...$names],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tag DROP FOREIGN KEY FK_389B78312469DE2');
        $this->addSql('DROP INDEX IDX_389B78312469DE2 ON tag');
        $this->addSql('DROP INDEX tag_upcoming_idx ON tag');
        $this->addSql('ALTER TABLE tag DROP upcoming_events, DROP category_id');
        $this->addSql('DROP TABLE category');
    }
}
