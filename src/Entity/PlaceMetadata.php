<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\Contracts\ExternalIdentifiableInterface;
use App\Repository\PlaceMetadataRepository;
use App\Utils\UnitOfWorkOptimizer;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Stringable;

#[ORM\Entity(repositoryClass: PlaceMetadataRepository::class)]
#[ORM\UniqueConstraint(name: 'place_metadata_external_id_unique', columns: ['external_id', 'external_origin'])]
final class PlaceMetadata implements ExternalIdentifiableInterface, Stringable
{
    use EntityIdentityTrait;

    #[ORM\ManyToOne(targetEntity: Place::class, inversedBy: 'metadatas')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Place $place = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private ?string $externalId = null;

    #[ORM\Column(type: Types::STRING, length: 63)]
    private ?string $externalOrigin = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $externalUpdatedAt = null;

    public function __toString(): string
    {
        return \sprintf('%s (%s)',
            $this->externalId,
            $this->externalOrigin
        );
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(string $externalId): self
    {
        $this->externalId = $externalId;

        return $this;
    }

    public function getExternalOrigin(): ?string
    {
        return $this->externalOrigin;
    }

    public function setExternalOrigin(string $externalOrigin): self
    {
        $this->externalOrigin = $externalOrigin;

        return $this;
    }

    public function getExternalUpdatedAt(): ?DateTimeImmutable
    {
        return $this->externalUpdatedAt;
    }

    public function setExternalUpdatedAt(?DateTimeImmutable $externalUpdatedAt): self
    {
        $this->externalUpdatedAt = UnitOfWorkOptimizer::getDateTimeValue($this->externalUpdatedAt, $externalUpdatedAt);

        return $this;
    }

    public function getPlace(): ?Place
    {
        return $this->place;
    }

    public function setPlace(?Place $place): self
    {
        $this->place = $place;

        return $this;
    }
}
