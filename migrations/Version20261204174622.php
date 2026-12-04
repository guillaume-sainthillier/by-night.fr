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
 * The tags merged into another spelling of them (MergedTag, app:tags:merge-duplicates): their pages redirect to the
 * kept tag's.
 */
final class Version20261204174622 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the tags merged into another one, whose pages redirect to it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE merged_tag (former_id INT NOT NULL, former_slug VARCHAR(128) NOT NULL, id INT AUTO_INCREMENT NOT NULL, tag_id INT NOT NULL, INDEX merged_tag_former_slug_idx (former_slug), UNIQUE INDEX merged_tag_former_id_unique (former_id), INDEX IDX_2A2EF9DABAD26311 (tag_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE merged_tag ADD CONSTRAINT FK_2A2EF9DABAD26311 FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE merged_tag');
    }
}
