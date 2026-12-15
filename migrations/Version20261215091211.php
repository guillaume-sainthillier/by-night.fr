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

final class Version20261215091211 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An index for the other events of the same day sorted by name, in a city that has many';
    }

    public function up(Schema $schema): void
    {
        // Built while the site keeps writing events
        $this->addSql('CREATE INDEX event_similar_name_idx ON `event` (start_date, draft, duplicate_of_id, name, place_id) ALGORITHM=INPLACE LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX event_similar_name_idx ON `event`');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
