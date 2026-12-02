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
 * The handle a member's passkeys are registered under (user.webauthn_user_handle), for the login by passkey without
 * password. A member who has passkeys keeps the one they were registered under, their id: jbtronics' second factor
 * checks each passkey against the member's handle. The others get 16 random bytes in hex.
 */
final class Version20261202121012 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give each member a random WebAuthn user handle, kept as their id for those who have passkeys';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD webauthn_user_handle VARCHAR(64) DEFAULT NULL, ALGORITHM=INSTANT');
        $this->addSql('UPDATE `user` u SET u.webauthn_user_handle = (SELECT MIN(k.user_handle) FROM webauthn_key k WHERE k.user_id = u.id)');
        $this->addSql('UPDATE `user` SET webauthn_user_handle = LOWER(HEX(RANDOM_BYTES(16))) WHERE webauthn_user_handle IS NULL');
        $this->addSql('ALTER TABLE `user` MODIFY webauthn_user_handle VARCHAR(64) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D649D13D977A ON `user` (webauthn_user_handle)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_8D93D649D13D977A ON `user`');
        $this->addSql('ALTER TABLE `user` DROP webauthn_user_handle');
    }
}
