<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace DoctrineMigrations;

use App\Security\TwoFactor\HashedBackupCodeManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The recovery codes stored hashed (App\Security\TwoFactor\HashedBackupCodeManager): each code is normalised, then
 * hashed with bcrypt at cost 10 as the backup_code hasher does, so that the codes the members kept still work. A
 * hash ($ first) is left as is: run again, the migration hashes nothing twice. A few codes in production (bcrypt takes
 * ~50 ms each): done here, not by a command after the deploy.
 */
final class Version20261202134426 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hash the recovery codes of the members';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllKeyValue('SELECT id, backup_codes FROM `user` WHERE backup_codes IS NOT NULL');
        foreach ($rows as $id => $json) {
            $codes = json_decode((string) $json, true, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($codes)) {
                continue;
            }

            $hashes = array_map(
                static fn (string $code): string => str_starts_with($code, '$') ? $code : password_hash(HashedBackupCodeManager::normalize($code), \PASSWORD_BCRYPT, ['cost' => 10]),
                array_values(array_map(strval(...), $codes)),
            );
            if ($hashes === $codes) {
                continue;
            }

            $this->addSql('UPDATE `user` SET backup_codes = :codes WHERE id = :id', [
                'codes' => json_encode($hashes, \JSON_THROW_ON_ERROR),
                'id' => $id,
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('A hashed recovery code cannot be read again.');
    }
}
