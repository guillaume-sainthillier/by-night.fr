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
 * The category of the events a tag names (Tag::$category, a value of App\Enum\Category), mapped by name where the
 * mapping is plain, and the tag's events to come (Tag::$upcomingEvents, counted by the next app:events:count-upcoming).
 * The other tags are mapped in the back office.
 */
final class Version20261204193443 extends AbstractMigration
{
    /**
     * The tags whose events are plainly of a category, by name (the collation compares them without case nor accents)
     *
     * @var array<string, list<string>> by category (App\Enum\Category's value)
     */
    public const array TAGS = [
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
        return 'Map the tags to the category of their events, and count their events to come';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tag ADD category VARCHAR(16) DEFAULT NULL, ADD upcoming_events INT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT');
        $this->addSql('CREATE INDEX tag_upcoming_idx ON tag (upcoming_events)');
        $this->addSql('CREATE INDEX tag_category_idx ON tag (category)');

        foreach (self::TAGS as $category => $names) {
            $this->addSql(
                \sprintf('UPDATE tag SET category = ? WHERE name IN (%s)', implode(', ', array_fill(0, \count($names), '?'))),
                [$category, ...$names],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX tag_category_idx ON tag');
        $this->addSql('DROP INDEX tag_upcoming_idx ON tag');
        $this->addSql('ALTER TABLE tag DROP category, DROP upcoming_events');
    }
}
