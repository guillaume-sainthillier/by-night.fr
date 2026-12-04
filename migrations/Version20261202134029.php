<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace DoctrineMigrations;

use App\Doctrine\EncryptedTextType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The TOTP secrets stored encrypted (App\Doctrine\EncryptedTextType, under ENCRYPTION_KEY): the column is widened, then
 * each secret not yet prefixed with its key version is encrypted through the type itself, the key being set by the
 * Kernel the console booted. Run again, it skips the secrets already encrypted.
 */
final class Version20261202134029 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Encrypt the TOTP secrets of the members';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` MODIFY google_authenticator_secret LONGTEXT DEFAULT NULL');

        $type = $this->connection->getConfiguration()->getTypeProvider()->get(EncryptedTextType::NAME);
        $rows = $this->connection->fetchAllKeyValue('SELECT id, google_authenticator_secret FROM `user` WHERE google_authenticator_secret IS NOT NULL AND google_authenticator_secret NOT LIKE :prefix', ['prefix' => EncryptedTextType::PREFIX . '%']);
        foreach ($rows as $id => $secret) {
            $this->addSql('UPDATE `user` SET google_authenticator_secret = :secret WHERE id = :id', [
                'secret' => $type->convertToDatabaseValue($secret, $this->platform),
                'id' => $id,
            ]);
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function down(Schema $schema): void
    {
        $type = $this->connection->getConfiguration()->getTypeProvider()->get(EncryptedTextType::NAME);
        $rows = $this->connection->fetchAllKeyValue('SELECT id, google_authenticator_secret FROM `user` WHERE google_authenticator_secret LIKE :prefix', ['prefix' => EncryptedTextType::PREFIX . '%']);
        foreach ($rows as $id => $secret) {
            $this->addSql('UPDATE `user` SET google_authenticator_secret = :secret WHERE id = :id', [
                'secret' => $type->convertToPHPValue($secret, $this->platform),
                'id' => $id,
            ]);
        }

        $this->addSql('ALTER TABLE `user` MODIFY google_authenticator_secret VARCHAR(64) DEFAULT NULL');
    }
}
