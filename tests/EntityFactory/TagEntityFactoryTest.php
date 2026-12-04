<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\EntityFactory;

use App\Dto\TagDto;
use App\Entity\Tag;
use App\EntityFactory\TagEntityFactory;
use App\Exception\UncreatableEntityException;
use PHPUnit\Framework\TestCase;

final class TagEntityFactoryTest extends TestCase
{
    /**
     * A source's "hip hop...." makes a tag "Hip hop", which its other spellings then find (TagName::key()).
     */
    public function testANewTagIsNamedAsTheTagsAreShown(): void
    {
        $tag = new TagEntityFactory()->create(null, TagDto::fromString('hip hop....'));

        self::assertSame('Hip hop', $tag->getName());
        self::assertSame('hip hop', $tag->getMatchKey());
    }

    /**
     * "66" (a department), "2018", a phone number: the event is imported without it.
     */
    public function testATagWithoutALetterIsNotCreated(): void
    {
        $this->expectException(UncreatableEntityException::class);

        new TagEntityFactory()->create(null, TagDto::fromString('66'));
    }

    /**
     * The sources spell a tag their own way: an import never renames it.
     */
    public function testAnExistingTagKeepsItsName(): void
    {
        $existing = new Tag()->setName('théâtre');

        self::assertSame('théâtre', new TagEntityFactory()->create($existing, TagDto::fromString('THEATRE'))->getName());
    }
}
