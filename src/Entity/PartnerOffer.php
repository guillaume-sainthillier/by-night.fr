<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\Enum\AffiliateNetwork;
use App\Enum\Category;
use App\Enum\PartnerOfferCategory;
use App\Picture\ImageFormats;
use App\Repository\PartnerOfferRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Stringable;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Vich\UploaderBundle\Entity\File as EmbeddedFile;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

/**
 * An affiliate program that sells no dated event (an aquarium, a river cruise, a sightseeing bus): shown with its
 * tracked link on the pages of the venues it is, of the cities it serves and of their events (PartnerOfferProvider).
 */
#[Vich\Uploadable]
#[ORM\Entity(repositoryClass: PartnerOfferRepository::class)]
#[ORM\Index(name: 'partner_offer_enabled_idx', columns: ['enabled'])]
class PartnerOffer implements Stringable
{
    use EntityIdentityTrait;
    use EntityTimestampableTrait;

    #[ORM\Column(type: Types::STRING, length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private ?string $name = null;

    /** One line under the name: « Le plus grand aquarium d'Europe, à Boulogne-sur-Mer » */
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $pitch = null;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: AffiliateNetwork::class)]
    #[Assert\NotNull]
    private ?AffiliateNetwork $network = null;

    /** The network's id of the program (Kwanko « P80209 »), for the back office only */
    #[ORM\Column(type: Types::STRING, length: 30, nullable: true)]
    #[Assert\Length(max: 30)]
    private ?string $programId = null;

    /** The tracked link or deeplink, as the network gives it */
    #[ORM\Column(type: Types::STRING, length: 2048)]
    #[Assert\NotBlank]
    #[Assert\Url(requireTld: true)]
    #[Assert\Length(max: 2048)]
    private ?string $url = null;

    /**
     * The partner's own sites (nausicaa.fr, their subdomains too): an event whose booking link or website is on one is
     * booked through the partner's tracked link, to that very page (getDeeplink()).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    #[Assert\All([new Assert\Hostname(requireTld: true)])]
    private array $hosts = [];

    #[ORM\Column(type: Types::STRING, length: 16, enumType: PartnerOfferCategory::class)]
    #[Assert\NotNull]
    private ?PartnerOfferCategory $category = null;

    /**
     * The events it suits (TheFork: dining, and the evening outings a dinner goes with): first on their pages, and
     * kept off the events of another category. None: every event alike. An event of no category yet is never kept
     * off, so a list narrows the offer to where it is out of place, not to where it is known to fit.
     *
     * @var list<Category>
     */
    #[ORM\Column(type: Types::JSON, enumType: Category::class)]
    private array $eventCategories = [];

    #[Vich\UploadableField(mapping: 'partner_offer_image', fileNameProperty: 'image.name', size: 'image.size', mimeType: 'image.mimeType', originalName: 'image.originalName', dimensions: 'image.dimensions')]
    #[Assert\Image(maxSize: ImageFormats::MAX_SIZE, mimeTypes: ImageFormats::MIME_TYPES)]
    private ?File $imageFile = null;

    #[ORM\Embedded(class: EmbeddedFile::class)]
    private EmbeddedFile $image;

    /**
     * The cities it is shown in.
     *
     * @var Collection<int, City>
     */
    #[ORM\ManyToMany(targetEntity: City::class)]
    #[ORM\JoinTable(name: 'partner_offer_city')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $cities;

    /**
     * The venues it is: shown first on their page and on their events.
     *
     * @var Collection<int, Place>
     */
    #[ORM\ManyToMany(targetEntity: Place::class)]
    #[ORM\JoinTable(name: 'partner_offer_place')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $places;

    /** In km: also shown in the cities this close to one of its cities (Parc Astérix around Paris) */
    #[ORM\Column(type: Types::SMALLINT, nullable: true, options: ['unsigned' => true])]
    #[Assert\Range(min: 1, max: 500)]
    private ?int $radius = null;

    /** Shown in every city of the country (TheFork, Musement) */
    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Country $country = null;

    /** The higher first, among the offers a page matches as closely */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $priority = 0;

    /** Off: kept, shown nowhere (a program paused or closed) */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $startDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $endDate = null;

    public function __construct()
    {
        $this->image = new EmbeddedFile();
        $this->cities = new ArrayCollection();
        $this->places = new ArrayCollection();
    }

    public function __toString(): string
    {
        return (string) $this->name;
    }

    /**
     * An offer shown nowhere is a mistake: it needs a city, a venue, a country, or a site whose events it books.
     */
    #[Assert\Callback]
    public function validateReach(ExecutionContextInterface $context): void
    {
        if ($this->cities->isEmpty() && $this->places->isEmpty() && null === $this->country && [] === $this->hosts) {
            $context
                ->buildViolation("Choisissez au moins une ville, un lieu, un pays ou un domaine où montrer l'offre.")
                ->atPath('cities')
                ->addViolation();
        }

        if (null !== $this->radius && $this->cities->isEmpty()) {
            $context
                ->buildViolation("Le rayon se compte autour des villes de l'offre : choisissez-en au moins une.")
                ->atPath('radius')
                ->addViolation();
        }

        if (null !== $this->startDate && null !== $this->endDate && $this->endDate < $this->startDate) {
            $context
                ->buildViolation('La date de fin est avant la date de début.')
                ->atPath('endDate')
                ->addViolation();
        }
    }

    /**
     * Whether it is shown on that day: enabled, and within its dates when it has some.
     */
    public function isShownOn(DateTimeImmutable $day): bool
    {
        $day = $day->setTime(0, 0);

        return $this->enabled
            && (null === $this->startDate || $this->startDate <= $day)
            && (null === $this->endDate || $this->endDate >= $day);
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

    public function getPitch(): ?string
    {
        return $this->pitch;
    }

    public function setPitch(?string $pitch): self
    {
        $this->pitch = $pitch;

        return $this;
    }

    public function getNetwork(): ?AffiliateNetwork
    {
        return $this->network;
    }

    public function setNetwork(?AffiliateNetwork $network): self
    {
        $this->network = $network;

        return $this;
    }

    public function getProgramId(): ?string
    {
        return $this->programId;
    }

    public function setProgramId(?string $programId): self
    {
        $this->programId = $programId;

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

    /**
     * @return list<string>
     */
    public function getHosts(): array
    {
        return $this->hosts;
    }

    /**
     * @param list<string> $hosts as typed: "https://www.nausicaa.fr/fr" is nausicaa.fr
     */
    public function setHosts(array $hosts): self
    {
        $this->hosts = array_values(array_unique(array_filter(array_map(self::normalizeHost(...), $hosts), static fn (string $host): bool => '' !== $host)));

        return $this;
    }

    /**
     * Whether the link is on one of the partner's sites, or a subdomain of one (billetterie.nausicaa.fr).
     */
    public function owns(string $url): bool
    {
        $host = parse_url($url, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            return false;
        }

        $host = mb_strtolower($host);

        return array_any($this->hosts, static fn (string $own): bool => $host === $own || str_ends_with($host, '.' . $own));
    }

    /**
     * The tracked link leading to that page of the partner's site instead of the one the network gave: its redirect
     * parameter (AffiliateNetwork::getDeeplinkParameter()) set to it.
     */
    public function getDeeplink(string $url): string
    {
        $link = (string) $this->url;
        $parameter = (string) $this->network?->getDeeplinkParameter();
        [$base, $query] = explode('?', $link, 2) + [1 => ''];
        [$query] = explode('#', $query, 2);
        $kept = array_filter(explode('&', $query), static fn (string $pair): bool => '' !== $pair && urldecode(explode('=', $pair, 2)[0]) !== $parameter);
        $kept[] = $parameter . '=' . rawurlencode($url);

        return $base . '?' . implode('&', $kept);
    }

    public function getCategory(): ?PartnerOfferCategory
    {
        return $this->category;
    }

    public function setCategory(?PartnerOfferCategory $category): self
    {
        $this->category = $category;

        return $this;
    }

    /**
     * @return list<Category>
     */
    public function getEventCategories(): array
    {
        return $this->eventCategories;
    }

    /**
     * @param list<Category> $eventCategories
     */
    public function setEventCategories(array $eventCategories): self
    {
        $this->eventCategories = array_values(array_unique($eventCategories, \SORT_REGULAR));

        return $this;
    }

    /**
     * Whether it is meant for the events of that category: always when it names none.
     */
    public function suits(Category $category): bool
    {
        return [] === $this->eventCategories || \in_array($category, $this->eventCategories, true);
    }

    public function getImageFile(): ?File
    {
        return $this->imageFile;
    }

    /**
     * If manually uploading a file (i.e. not using Symfony Form) ensure an instance
     * of 'UploadedFile' is injected into this setter to trigger the update.
     */
    public function setImageFile(?File $imageFile = null): self
    {
        $this->imageFile = $imageFile;

        return $this;
    }

    public function getImage(): EmbeddedFile
    {
        return $this->image;
    }

    public function setImage(EmbeddedFile $image): self
    {
        $this->image = $image;

        return $this;
    }

    public function hasImage(): bool
    {
        return '' !== (string) $this->image->getName();
    }

    /**
     * @return Collection<int, City>
     */
    public function getCities(): Collection
    {
        return $this->cities;
    }

    public function addCity(City $city): self
    {
        if (!$this->cities->contains($city)) {
            $this->cities->add($city);
        }

        return $this;
    }

    public function removeCity(City $city): self
    {
        $this->cities->removeElement($city);

        return $this;
    }

    /**
     * @return Collection<int, Place>
     */
    public function getPlaces(): Collection
    {
        return $this->places;
    }

    public function addPlace(Place $place): self
    {
        if (!$this->places->contains($place)) {
            $this->places->add($place);
        }

        return $this;
    }

    public function removePlace(Place $place): self
    {
        $this->places->removeElement($place);

        return $this;
    }

    public function getRadius(): ?int
    {
        return $this->radius;
    }

    public function setRadius(?int $radius): self
    {
        $this->radius = $radius;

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

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): self
    {
        $this->priority = $priority;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getStartDate(): ?DateTimeImmutable
    {
        return $this->startDate;
    }

    public function setStartDate(?DateTimeImmutable $startDate): self
    {
        $this->startDate = $startDate;

        return $this;
    }

    public function getEndDate(): ?DateTimeImmutable
    {
        return $this->endDate;
    }

    public function setEndDate(?DateTimeImmutable $endDate): self
    {
        $this->endDate = $endDate;

        return $this;
    }

    private static function normalizeHost(string $host): string
    {
        $host = mb_strtolower(mb_trim($host));
        $host = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
        $host = (string) preg_replace('#[/?\#:].*$#', '', $host);

        return (string) preg_replace('/^www\./', '', $host);
    }
}
