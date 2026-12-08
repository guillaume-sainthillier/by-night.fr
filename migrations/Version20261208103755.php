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
 * The categories of events a partner offer suits (PartnerOffer::$eventCategories). The offers already there get none,
 * shown on every event as before: added nullable, filled, then made NOT NULL.
 */
final class Version20261208103755 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the categories of events a partner offer suits';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partner_offer ADD event_categories JSON DEFAULT NULL AFTER category');
        $this->addSql("UPDATE partner_offer SET event_categories = '[]'");
        $this->addSql('ALTER TABLE partner_offer MODIFY event_categories JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partner_offer DROP event_categories');
    }
}
