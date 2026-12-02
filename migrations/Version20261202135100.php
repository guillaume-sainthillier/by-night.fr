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
 * When a member's sessions were revoked (user.sessions_revoked_at, by the reset of their 2FA): the sessions opened
 * before are logged out (App\Security\RevokedSessionListener). Added in place, without copying the table.
 */
final class Version20261202135100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record when the sessions of a member were revoked';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD sessions_revoked_at DATETIME DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP sessions_revoked_at');
    }
}
