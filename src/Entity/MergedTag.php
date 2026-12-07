<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\Repository\MergedTagRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A tag merged into another spelling of it ("Concerts" into "Concert", 259 of them in v6.49.0, by a one-shot command
 * since removed): its pages (/{location}/agenda/tag/{slug}--{id}, and the older /agenda/tag/{slug}) redirect to those of
 * the tag that took its events (TagRedirectManager).
 */
#[ORM\Entity(repositoryClass: MergedTagRepository::class)]
#[ORM\UniqueConstraint(name: 'merged_tag_former_id_unique', columns: ['former_id'])]
#[ORM\Index(name: 'merged_tag_former_slug_idx', columns: ['former_slug'])]
final class MergedTag
{
    use EntityIdentityTrait;

    public function __construct(
        #[ORM\Column(type: Types::INTEGER)]
        private int $formerId,

        #[ORM\Column(type: Types::STRING, length: 128)]
        private string $formerSlug,

        #[ORM\ManyToOne(targetEntity: Tag::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Tag $tag,
    ) {
    }

    public function getFormerId(): int
    {
        return $this->formerId;
    }

    public function getFormerSlug(): string
    {
        return $this->formerSlug;
    }

    public function getTag(): Tag
    {
        return $this->tag;
    }
}
