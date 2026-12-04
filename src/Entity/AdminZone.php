<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\Doctrine\Sluggable\CitySlugHandler;
use App\Repository\AdminZoneRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Stringable;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * GeoNames geography, read far more than written: the import pipeline loads thousands of cities
 * per batch through places. DEFERRED_EXPLICIT (inherited by City, AdminZone1 and AdminZone2) keeps
 * every flush from diffing them all and from writing a zone nobody persist()ed: only the
 * GeoNames importer and the back-office, which both persist() explicitly, can change one.
 */
#[ORM\Index(name: 'admin_zone_type_name_idx', columns: ['type', 'name'])]
#[ORM\Index(name: 'admin_zone_type_population_idx', columns: ['type', 'population'])]
#[ORM\Index(name: 'admin_zone_type_upcoming_idx', columns: ['type', 'upcoming_events', 'population'])]
#[ORM\Index(name: 'admin_zone_type_country_upcoming_idx', columns: ['type', 'country_id', 'upcoming_events', 'population'])]
#[ORM\Index(name: 'admin_zone_type_metropolis_idx', columns: ['type', 'is_metropolis'])]
#[ORM\Index(name: 'admin_zone_country_official_code_idx', columns: ['country_id', 'official_code'])]
#[ORM\Index(name: 'admin_zone_type_latitude_idx', columns: ['type', 'latitude', 'longitude', 'upcoming_events'])]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'type', type: 'string', length: 10)]
#[ORM\DiscriminatorMap(['PPL' => 'City', 'ADM1' => 'AdminZone1', 'ADM2' => 'AdminZone2'])]
#[ORM\Entity(repositoryClass: AdminZoneRepository::class)]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\HasLifecycleCallbacks]
abstract class AdminZone implements Stringable
{
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\Id]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:city:details', 'elasticsearch:user:details', 'elasticsearch:place:details'])]
    protected ?int $id = null;

    #[ORM\Column(length: 200, unique: true)]
    #[Ignore]
    #[Gedmo\Slug(fields: ['name'])]
    // A city's slug is never a country's: they share the URLs
    #[Gedmo\SlugHandler(class: CitySlugHandler::class)]
    protected ?string $slug = null;

    #[ORM\Column(type: Types::STRING, length: 200)]
    #[Groups(['elasticsearch:city:details'])]
    protected ?string $name = null;

    #[ORM\Column(type: Types::FLOAT)]
    protected float $latitude = 0.0;

    #[ORM\Column(type: Types::FLOAT)]
    protected float $longitude = 0.0;

    #[ORM\Column(type: Types::INTEGER)]
    #[Groups(['elasticsearch:city:details'])]
    protected int $population = 0;

    #[ORM\ManyToOne(targetEntity: Country::class, fetch: 'EXTRA_LAZY')]
    protected ?Country $country = null;

    #[ORM\Column(name: 'admin1_code', type: Types::STRING, length: 20, nullable: true)]
    #[Ignore]
    protected ?string $admin1Code = null;

    #[ORM\Column(name: 'admin2_code', type: Types::STRING, length: 80, nullable: true)]
    #[Ignore]
    protected ?string $admin2Code = null;

    /**
     * @return float[]
     *
     * @psalm-return array{lat: float, lon: float}
     */
    #[Groups(['elasticsearch:city:details', 'elasticsearch:event:details', 'elasticsearch:place:details'])]
    #[SerializedName('location')]
    public function getLocation(): array
    {
        return [
            'lat' => $this->latitude,
            'lon' => $this->longitude,
        ];
    }

    public function __toString(): string
    {
        return $this->name ?: '';
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(float $latitude): static
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setLongitude(float $longitude): static
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getPopulation(): ?int
    {
        return $this->population;
    }

    public function setPopulation(int $population): static
    {
        $this->population = $population;

        return $this;
    }

    public function getAdmin1Code(): ?string
    {
        return $this->admin1Code;
    }

    public function setAdmin1Code(?string $admin1Code): static
    {
        $this->admin1Code = $admin1Code;

        return $this;
    }

    public function getAdmin2Code(): ?string
    {
        return $this->admin2Code;
    }

    public function setAdmin2Code(?string $admin2Code): static
    {
        $this->admin2Code = $admin2Code;

        return $this;
    }

    public function getCountry(): ?Country
    {
        return $this->country;
    }

    public function setCountry(?Country $country): static
    {
        $this->country = $country;

        return $this;
    }
}
