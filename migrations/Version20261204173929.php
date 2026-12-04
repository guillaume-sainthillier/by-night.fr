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
 * The key the spellings of a tag share (Tag::$matchKey, TagName::key()): an import naming "Concerts" finds the tag
 * "Concert". Empty for the tags so far until app:tags:merge-duplicates fills it, set by Tag::setName() for the others.
 */
final class Version20261204173929 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the key the spellings of a tag share';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tag ADD match_key VARCHAR(128) DEFAULT NULL, ALGORITHM=INSTANT');
        $this->addSql('CREATE INDEX tag_match_key_idx ON tag (match_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX tag_match_key_idx ON tag');
        $this->addSql('ALTER TABLE tag DROP match_key');
    }
}
