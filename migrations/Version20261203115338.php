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
 * The order a publisher keeps for its list of events (Publisher::$eventListSort): none for every publisher so far,
 * their list keeps its order, the events created last first.
 */
final class Version20261203115338 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let publishers keep the order of their list of events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE publisher ADD event_list_sort VARCHAR(16) DEFAULT NULL, ADD event_list_sort_order VARCHAR(4) DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE publisher DROP event_list_sort, DROP event_list_sort_order');
    }
}
