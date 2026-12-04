<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\App\Location;
use App\Contracts\ExternalIdentifiableInterface;
use App\Contracts\ExternalIdentifiablesInterface;
use App\Contracts\InternalIdentifiableInterface;
use App\Contracts\PrefixableObjectKeyInterface;
use App\Reject\Reject;
use App\Repository\PlaceRepository;
use App\Utils\ObjectKey;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Stringable;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Index(name: 'place_name_idx', columns: ['name'])]
#[ORM\Index(name: 'place_slug_idx', columns: ['slug'])]
#[ORM\Index(name: 'place_external_id_idx', columns: ['external_id'])]
#[ORM\Index(name: 'place_upcoming_idx', columns: ['upcoming_events'])]
#[ORM\Index(name: 'place_city_upcoming_idx', columns: ['city_id', 'upcoming_events'])]
#[ORM\Entity(repositoryClass: PlaceRepository::class)]
#[ORM\HasLifecycleCallbacks]
class Place implements Stringable, ExternalIdentifiablesInterface, InternalIdentifiableInterface, PrefixableObjectKeyInterface
{
    use EntityTimestampableTrait;

    /** The prefix of this entity's keys and of its DTO's, see ObjectKey */
    final public const string KEY_PREFIX = 'place';

    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:place:details'])]
    private ?int $id = null;

    /**
     * @var Collection<int, PlaceMetadata>
     */
    #[ORM\OneToMany(targetEntity: PlaceMetadata::class, mappedBy: 'place', cascade: ['persist', 'remove'])]
    private Collection $metadatas;

    /**
     * @var Collection<int, PlaceNameSlug>
     */
    #[ORM\OneToMany(targetEntity: PlaceNameSlug::class, mappedBy: 'place', cascade: ['persist', 'remove'])]
    private Collection $nameSlugs;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:place:details'])]
    private ?string $cityName = null;

    #[ORM\Column(type: Types::STRING, length: 7, nullable: true)]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:place:details'])]
    private ?string $cityPostalCode = null;

    #[ORM\Column(type: Types::STRING, length: 256, nullable: true)]
    private ?string $facebookId = null;

    #[ORM\ManyToOne(targetEntity: City::class)]
    #[ORM\JoinColumn]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:place:details'])]
    private ?City $city = null;

    private ?ZipCity $zipCity = null;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn]
    #[Groups(['elasticsearch:event:details'])]
    private ?Country $country = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $junk = null;

    /** Published events to come, recounted nightly and after each change on the site (see UpcomingEventCounter) */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    #[Groups(['elasticsearch:place:details'])]
    private int $upcomingEvents = 0;

    private ?string $countryName = null;

    private ?Reject $reject = null;

    private ?Location $location = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:place:details'])]
    private ?string $street = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?float $latitude = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?float $longitude = null;

    #[Assert\NotBlank(message: 'Vous devez indiquer le lieu de votre événement')]
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups(['elasticsearch:event:details', 'elasticsearch:place:details'])]
    private ?string $name = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Gedmo\Slug(fields: ['name'], unique: false)]
    private ?string $slug = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $path = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $url = null;

    public function __construct()
    {
        $this->metadatas = new ArrayCollection();
        $this->nameSlugs = new ArrayCollection();
    }

    public function getKeyPrefix(): string
    {
        return self::KEY_PREFIX;
    }

    public function getInternalId(): ?string
    {
        if (null === $this->getId()) {
            return null;
        }

        return ObjectKey::internal(self::KEY_PREFIX, $this->getId());
    }

    /**
     * {@inheritDoc}
     *
     * @return Collection<int, PlaceMetadata>
     */
    public function getExternalIdentifiables(): Collection
    {
        return $this->metadatas;
    }

    public function hasMetadata(ExternalIdentifiableInterface $externalIdentifiable): bool
    {
        if (null === $externalIdentifiable->getExternalOrigin() || null === $externalIdentifiable->getExternalId()) {
            return false;
        }

        foreach ($this->getExternalIdentifiables() as $metadata) {
            if ($metadata->getExternalId() === $externalIdentifiable->getExternalId()
                && $metadata->getExternalOrigin() === $externalIdentifiable->getExternalOrigin()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the venue has a page, in its city or its country: the search lists those only (the place index).
     */
    public function isSearchable(): bool
    {
        return null !== $this->city || null !== $this->country;
    }

    public function getLocationSlug(): ?string
    {
        return $this->getLocation()->getSlug();
    }

    public function getLocation(): Location
    {
        if (null !== $this->location) {
            return $this->location;
        }

        $location = new Location();
        $location->setCity($this->city);
        $location->setCountry($this->country);

        return $this->location = $location;
    }

    public function getZipCity(): ?ZipCity
    {
        return $this->zipCity;
    }

    public function setZipCity(?ZipCity $zipCity): self
    {
        $this->zipCity = $zipCity;

        return $this;
    }

    public function getCountryName(): ?string
    {
        return $this->countryName;
    }

    public function setCountryName(?string $countryName): self
    {
        $this->countryName = $countryName;

        return $this;
    }

    public function getReject(): ?Reject
    {
        return $this->reject;
    }

    public function setReject(?Reject $reject = null): self
    {
        $this->reject = $reject;

        return $this;
    }

    public function __toString(): string
    {
        return \sprintf('%s (#%s)',
            $this->name,
            $this->id
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): self
    {
        $this->externalId = $externalId;

        return $this;
    }

    public function getStreet(): ?string
    {
        return $this->street;
    }

    public function setStreet(?string $street): self
    {
        $this->street = $street;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): self
    {
        $this->slug = $slug;

        return $this;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function setPath(?string $path): self
    {
        $this->path = $path;

        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function getCityName(): ?string
    {
        return $this->cityName;
    }

    public function setCityName(?string $cityName): self
    {
        $this->cityName = $cityName;

        return $this;
    }

    public function getCityPostalCode(): ?string
    {
        return $this->cityPostalCode;
    }

    public function setCityPostalCode(?string $cityPostalCode): self
    {
        $this->cityPostalCode = $cityPostalCode;

        return $this;
    }

    public function getFacebookId(): ?string
    {
        return $this->facebookId;
    }

    public function setFacebookId(?string $facebookId): self
    {
        $this->facebookId = $facebookId;

        return $this;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    public function setCity(?City $city): self
    {
        $this->city = $city;

        return $this;
    }

    public function getCountry(): ?Country
    {
        return $this->country;
    }

    public function setCountry(?Country $country): self
    {
        $this->country = $country;

        return $this;
    }

    public function getJunk(): ?bool
    {
        return $this->junk;
    }

    public function setJunk(?bool $junk): self
    {
        $this->junk = $junk;

        return $this;
    }

    public function getUpcomingEvents(): int
    {
        return $this->upcomingEvents;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(?float $latitude): self
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setLongitude(?float $longitude): self
    {
        $this->longitude = $longitude;

        return $this;
    }

    /**
     * @return Collection<int, PlaceMetadata>
     */
    public function getMetadatas(): Collection
    {
        return $this->metadatas;
    }

    public function addMetadata(PlaceMetadata $metadata): self
    {
        if (!$this->metadatas->contains($metadata)) {
            $this->metadatas[] = $metadata;
            $metadata->setPlace($this);
        }

        return $this;
    }

    public function removeMetadata(PlaceMetadata $metadata): self
    {
        if ($this->metadatas->removeElement($metadata)) {
            // set the owning side to null (unless already changed)
            if ($metadata->getPlace() === $this) {
                $metadata->setPlace(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, PlaceNameSlug>
     */
    public function getNameSlugs(): Collection
    {
        return $this->nameSlugs;
    }

    public function hasNameSlug(string $slug): bool
    {
        foreach ($this->nameSlugs as $nameSlug) {
            if ($nameSlug->getSlug() === $slug) {
                return true;
            }
        }

        return false;
    }

    public function addNameSlug(PlaceNameSlug $nameSlug): self
    {
        if (!$this->nameSlugs->contains($nameSlug)) {
            $this->nameSlugs[] = $nameSlug;
            $nameSlug->setPlace($this);
        }

        return $this;
    }

    public function removeNameSlug(PlaceNameSlug $nameSlug): self
    {
        if ($this->nameSlugs->removeElement($nameSlug)) {
            if ($nameSlug->getPlace() === $this) {
                $nameSlug->setPlace(null);
            }
        }

        return $this;
    }

    public function isJunk(): ?bool
    {
        return $this->junk;
    }
}
