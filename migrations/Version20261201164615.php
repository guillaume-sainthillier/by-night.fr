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
 * The partner offers (PartnerOffer): the affiliate programs that sell no dated event, shown on the pages of the cities
 * and venues they are matched to. New tables only, nothing existing is touched.
 */
final class Version20261201164615 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the partner offers and the cities and venues they are shown on';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE partner_offer (name VARCHAR(120) NOT NULL, pitch VARCHAR(255) NOT NULL, network VARCHAR(16) NOT NULL, program_id VARCHAR(30) DEFAULT NULL, url VARCHAR(2048) NOT NULL, category VARCHAR(16) NOT NULL, radius SMALLINT UNSIGNED DEFAULT NULL, priority SMALLINT DEFAULT 0 NOT NULL, enabled TINYINT DEFAULT 1 NOT NULL, start_date DATE DEFAULT NULL, end_date DATE DEFAULT NULL, id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, image_name VARCHAR(255) DEFAULT NULL, image_original_name VARCHAR(255) DEFAULT NULL, image_mime_type VARCHAR(255) DEFAULT NULL, image_size INT DEFAULT NULL, image_dimensions LONGTEXT DEFAULT NULL, country_id VARCHAR(2) DEFAULT NULL, INDEX partner_offer_enabled_idx (enabled), INDEX IDX_3AEA2B5BF92F3E70 (country_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE partner_offer_city (partner_offer_id INT NOT NULL, city_id INT NOT NULL, INDEX IDX_C9522FC53007F254 (partner_offer_id), INDEX IDX_C9522FC58BAC62AF (city_id), PRIMARY KEY (partner_offer_id, city_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE partner_offer_place (partner_offer_id INT NOT NULL, place_id INT NOT NULL, INDEX IDX_BE43986A3007F254 (partner_offer_id), INDEX IDX_BE43986ADA6A219 (place_id), PRIMARY KEY (partner_offer_id, place_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE partner_offer ADD CONSTRAINT FK_3AEA2B5BF92F3E70 FOREIGN KEY (country_id) REFERENCES country (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE partner_offer_city ADD CONSTRAINT FK_C9522FC53007F254 FOREIGN KEY (partner_offer_id) REFERENCES partner_offer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE partner_offer_city ADD CONSTRAINT FK_C9522FC58BAC62AF FOREIGN KEY (city_id) REFERENCES admin_zone (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE partner_offer_place ADD CONSTRAINT FK_BE43986A3007F254 FOREIGN KEY (partner_offer_id) REFERENCES partner_offer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE partner_offer_place ADD CONSTRAINT FK_BE43986ADA6A219 FOREIGN KEY (place_id) REFERENCES place (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE partner_offer_city');
        $this->addSql('DROP TABLE partner_offer_place');
        $this->addSql('DROP TABLE partner_offer');
    }
}
