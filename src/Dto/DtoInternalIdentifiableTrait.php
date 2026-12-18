<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Dto;

use App\Utils\ObjectKey;

/**
 * The id of the entity a DTO was resolved to ($entityId, declared by the DTO with the type of the entity's id) and
 * its ObjectKey::internal(), under the DTO's getKeyPrefix().
 */
trait DtoInternalIdentifiableTrait
{
    public function setIdentifierFromEntity(object $entity): void
    {
        $this->entityId = $entity->getId();
    }

    public function getInternalId(): ?string
    {
        if (null === $this->entityId) {
            return null;
        }

        return ObjectKey::internal($this->getKeyPrefix(), $this->entityId);
    }
}
