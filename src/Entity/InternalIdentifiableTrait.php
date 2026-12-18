<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\Utils\ObjectKey;

/**
 * The key prefix of an entity (its KEY_PREFIX) and the ObjectKey::internal() of its database id, null until it has
 * one.
 */
trait InternalIdentifiableTrait
{
    public function getKeyPrefix(): string
    {
        return self::KEY_PREFIX;
    }

    public function getInternalId(): ?string
    {
        $id = $this->getId();
        if (null === $id) {
            return null;
        }

        return ObjectKey::internal(self::KEY_PREFIX, $id);
    }
}
