<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Repository;

use App\Factory\MergedTagFactory;
use App\Factory\TagFactory;
use App\Repository\MergedTagRepository;
use App\Tests\AppKernelTestCase;

/**
 * "Concerts" (840) was merged into "Concert": its id and its slug lead there (TagRedirectManager).
 */
final class MergedTagRepositoryTest extends AppKernelTestCase
{
    public function testAMergedTagLeadsToTheTagThatTookItsEvents(): void
    {
        $concert = TagFactory::createOne(['name' => 'Concert']);
        MergedTagFactory::createOne(['formerId' => 840, 'formerSlug' => 'concerts', 'tag' => $concert]);
        $mergedTags = self::getContainer()->get(MergedTagRepository::class);

        self::assertSame($concert->getId(), $mergedTags->findTagByFormerId(840)?->getId());
        self::assertSame($concert->getId(), $mergedTags->findTagByFormerSlug('concerts')?->getId());
        self::assertNull($mergedTags->findTagByFormerId(841));
        self::assertNull($mergedTags->findTagByFormerSlug('concert'));
    }
}
