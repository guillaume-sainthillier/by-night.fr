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
 * What an event is (Event::$category, a value of App\Enum\Category), beside the category its source names it
 * (Event::$sourceCategory, category_id). Instant: no copy of the table. Filled by app:events:categorize (--all once,
 * then nightly over the events to come), by the imports and by the members' forms.
 *
 * The old text columns category and theme, superseded by the tags, stay: dropping their 380,000 values is a decision
 * of its own.
 */
final class Version20261204201552 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add what an event is, from the categories';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `event` ADD category_slug VARCHAR(16) DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `event` DROP category_slug');
    }
}
