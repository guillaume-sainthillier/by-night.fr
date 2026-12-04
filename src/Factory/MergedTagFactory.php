<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Factory;

use App\Entity\MergedTag;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<MergedTag>
 */
final class MergedTagFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return MergedTag::class;
    }

    protected function defaults(): array
    {
        return [
            'formerId' => self::faker()->unique()->numberBetween(100_000, 999_999),
            'formerSlug' => self::faker()->unique()->slug(2),
            'tag' => TagFactory::new(),
        ];
    }
}
