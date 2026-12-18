<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Dto;

use App\Contracts\DependencyObjectInterface;
use App\Contracts\DtoEntityIdentifierResolvableInterface;
use App\Contracts\InternalIdentifiableInterface;
use App\Contracts\PrefixableObjectKeyInterface;
use App\Entity\User;
use App\Utils\ObjectKey;

/**
 * @implements DtoEntityIdentifierResolvableInterface<User>
 */
final class UserDto implements DependencyObjectInterface, DtoEntityIdentifierResolvableInterface, InternalIdentifiableInterface, PrefixableObjectKeyInterface
{
    use DtoInternalIdentifiableTrait;

    public ?int $entityId = null;

    public function getKeyPrefix(): string
    {
        return User::KEY_PREFIX;
    }

    public function getUniqueKey(): string
    {
        return $this->getInternalId() ?? ObjectKey::transient($this->getKeyPrefix(), $this);
    }
}
