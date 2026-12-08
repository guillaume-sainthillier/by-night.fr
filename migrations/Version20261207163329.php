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
 * The partners' own sites (PartnerOffer::$hosts): the events whose booking link or website is on one are booked
 * through the partner's tracked link. The offers already there get none: added nullable, filled, then made NOT NULL.
 */
final class Version20261207163329 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Add the partner offers' own sites";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partner_offer ADD hosts JSON DEFAULT NULL AFTER url');
        $this->addSql("UPDATE partner_offer SET hosts = '[]'");
        $this->addSql('ALTER TABLE partner_offer MODIFY hosts JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partner_offer DROP hosts');
    }
}
