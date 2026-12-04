<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\EntityFactory;

use App\Contracts\EntityFactoryInterface;
use App\Dto\TagDto;
use App\Entity\Tag;
use App\Exception\UncreatableEntityException;
use App\Utils\TagName;

/**
 * @implements EntityFactoryInterface<TagDto, Tag>
 */
final readonly class TagEntityFactory implements EntityFactoryInterface
{
    public function supports(string $dtoClassName): bool
    {
        return TagDto::class === $dtoClassName;
    }

    public function create(?object $entity, object $dto): object
    {
        // Create new tag via repository (handles caching)
        if (null === $dto->name || '' === trim($dto->name)) {
            throw new UncreatableEntityException('Tag has no name');
        }

        // "66", "2018", "0696733948", "-": the event is imported without it
        if (null === $entity && !TagName::isMeaningful($dto->name)) {
            throw new UncreatableEntityException('Tag has no letter');
        }

        // An existing tag keeps its name: the sources spell it their own way ("Théâtre",
        // "THEATRE"), and each import would otherwise rename it after the last one read. A
        // new one is named as the tags are shown: "hip hop...." is "Hip hop"
        if (null === $entity) {
            $name = TagName::normalize($dto->name);
            $entity = new Tag();
            $entity->setName('' === $name ? trim($dto->name) : $name);
        }

        return $entity;
    }
}
