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
use App\Contracts\InternalIdentifiableInterface;
use App\Contracts\PrefixableObjectKeyInterface;
use App\Enum\Category;
use App\Enum\DuplicateReason;
use App\Enum\EventStatus;
use App\Parser\AffiliateParsers;
use App\Picture\ImageFormats;
use App\Reject\Reject;
use App\Repository\EventRepository;
use App\Utils\StartingPrice;
use App\Utils\UnitOfWorkOptimizer;
use DateTimeImmutable;
use DateTimeInterface;
use Deprecated;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\ReadableCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use FOS\ElasticaBundle\Doctrine\ConditionalUpdate;
use Gedmo\Mapping\Annotation as Gedmo;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use SortDirection;
use Stringable;

use function Symfony\Component\Clock\now;

use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Entity\File as EmbeddedFile;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[Vich\Uploadable]
#[ORM\Index(name: 'event_slug_idx', columns: ['slug'])]
#[ORM\Index(name: 'event_start_date_idx', columns: ['start_date'])]
#[ORM\Index(name: 'event_place_upcoming_idx', columns: ['place_id', 'duplicate_of_id', 'draft', 'end_date'])]
#[ORM\Index(name: 'event_place_start_date_idx', columns: ['place_id', 'start_date'])]
#[ORM\Index(name: 'event_similar_idx', columns: ['start_date', 'draft', 'duplicate_of_id', 'place_id'])]
// The same day's events of a city that has many, in name order: MySQL walks them in that order and stops at the page's
// end instead of sorting the whole day of the country (EventRepository::findAllSimilarsQueryBuilder())
#[ORM\Index(name: 'event_similar_name_idx', columns: ['start_date', 'draft', 'duplicate_of_id', 'name', 'place_id'])]
#[ORM\Index(name: 'event_upcoming_idx', columns: ['duplicate_of_id', 'draft', 'end_date', 'participations', 'place_id'])]
#[ORM\Index(name: 'event_popular_idx', columns: ['duplicate_of_id', 'draft', 'has_image', 'end_date', 'start_date', 'participations', 'place_id'])]
#[ORM\UniqueConstraint(name: 'event_external_id_unique', columns: ['external_id', 'external_origin'])]
#[ORM\UniqueConstraint(name: 'event_publisher_external_reference_unique', columns: ['publisher_id', 'external_reference'])]
#[ORM\Index(name: 'event_from_data_idx', columns: ['from_data'])]
#[ORM\Index(name: 'event_identity_hash_idx', columns: ['identity_hash'])]
#[ORM\Index(name: 'event_image_name_idx', columns: ['image_name'])]
#[ORM\Index(name: 'event_image_system_name_idx', columns: ['image_system_name'])]
// The events whose followers are still to hear of a change (OutingChangeNotifier::sendFlagged()): a handful at a time
#[ORM\Index(name: 'event_flagged_for_alert_at_idx', columns: ['flagged_for_alert_at'])]
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: '`event`')]
#[ORM\HasLifecycleCallbacks]
final class Event implements Stringable, ExternalIdentifiableInterface, InternalIdentifiableInterface, PrefixableObjectKeyInterface, ConditionalUpdate
{
    use EntityTimestampableTrait;
    use InternalIdentifiableTrait;

    /** The prefix of this entity's keys and of its DTO's, see ObjectKey */
    public const string KEY_PREFIX = 'event';

    /** The characters an external reference holds */
    public const int EXTERNAL_REFERENCE_LENGTH = 100;

    /** The sessions its search document holds at most: Elasticsearch refuses a document of more than 10,000 nested objects */
    final public const int INDEXED_SESSIONS = 1000;

    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\GeneratedValue]
    #[Groups(['elasticsearch:event:details'])]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(type: Types::STRING, length: 63, nullable: true)]
    private ?string $externalOrigin = null;

    /**
     * The publisher's own key for its event (its ticketing's id, a row of its spreadsheet), unique among its events: an
     * import matches the event by it. Unlike externalId, which belongs to the source it was imported from.
     */
    #[ORM\Column(type: Types::STRING, length: self::EXTERNAL_REFERENCE_LENGTH, nullable: true)]
    private ?string $externalReference = null;

    #[ORM\Column(length: 255)]
    #[Gedmo\Slug(fields: ['name'], unique: false)]
    private ?string $slug = null;

    #[Assert\NotBlank(message: "N'oubliez pas de décrire votre événement\u{a0}!")]
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $description = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $externalUpdatedAt = null;

    #[Assert\NotBlank(message: 'Vous devez donner une date à votre événement')]
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    private ?DateTimeImmutable $startDate;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    private ?DateTimeImmutable $endDate = null;

    /**
     * The time the first session starts, when the source gives one: the dates are days. With $endTime, the time
     * the last session ends, they make the span of the event (startDate startTime → endDate endTime), not a slot
     * every session shares: the sessions carry their own times. An event without timesheets is one session,
     * whose times these are.
     */
    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $startTime = null;

    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $endTime = null;

    /**
     * What the times cannot say ("À 20h, de 21h à minuit"), shared by every session: a plain slot is in the times.
     */
    #[ORM\Column(type: Types::STRING, length: 256, nullable: true)]
    private ?string $hours = null;

    #[ORM\Column(type: Types::STRING, length: 16, nullable: true, enumType: EventStatus::class)]
    private ?EventStatus $status = null;

    // A whole announcement at times: Sowprog cancel reasons run to 924 characters
    #[ORM\Column(type: Types::STRING, length: 2000, nullable: true)]
    private ?string $statusMessage = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?float $latitude = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?float $longitude = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $address = null;

    #[ORM\Column(type: Types::STRING, length: 128, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $type = null;

    /**
     * The audiences the event is for (Audience values; the column keeps the name of the agenda types they were), as
     * last found by the nightly app:events:classify-agenda-types: the pages of Famille and Étudiant and their counts
     * read them instead of running a full-text search on each page.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::SIMPLE_ARRAY, length: 63, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private array $agendaTypes = [];

    /** @deprecated Use $sourceCategory (Tag) instead */
    #[ORM\Column(name: 'category', type: Types::STRING, length: 128, nullable: true)]
    #[Ignore]
    private ?string $categoryLegacy = null;

    /** @deprecated Use $themes instead */
    #[ORM\Column(name: 'theme', type: Types::STRING, length: 128, nullable: true)]
    #[Ignore]
    private ?string $themeLegacy = null;

    /**
     * The category as its source names it ("Concerts live", "En ville"), a tag: what its tag pages, its category
     * counts and its search document (as "category") read. What the event is, is $category.
     */
    #[ORM\ManyToOne(targetEntity: Tag::class)]
    #[ORM\JoinColumn(name: 'category_id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['elasticsearch:event:details'])]
    #[SerializedName('category')]
    private ?Tag $sourceCategory = null;

    /**
     * What the event is (Concert, Théâtre…): chosen by its member, else given by its tags' categories
     * (EventCategoryResolver). Not shown yet: the pages still read $sourceCategory and the agenda types.
     */
    #[ORM\Column(name: 'category_slug', type: Types::STRING, length: 16, nullable: true, enumType: Category::class)]
    private ?Category $category = null;

    /**
     * @var Collection<int, Tag>
     */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[ORM\JoinTable(name: 'event_tag')]
    #[Groups(['elasticsearch:event:details'])]
    private Collection $themes;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $phoneContacts = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $mailContacts = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $websiteContacts = null;

    /**
     * Where to book or buy a ticket, as the source tells it apart from its other links (the registration link of
     * OpenAgenda, the booking contact of DATAtourisme). The ticketing feeds have none: their source is the ticketing.
     */
    #[ORM\Column(type: Types::STRING, length: 1024, nullable: true)]
    private ?string $ticketUrl = null;

    /**
     * The artists on stage, as the source names them (the headliner first).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $performers = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $reservationTelephone = null;

    /** @deprecated  */
    #[Assert\Email]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $reservationEmail = null;

    /** @deprecated  */
    #[Assert\Url(requireTld: false)]
    #[ORM\Column(type: Types::STRING, length: 512, nullable: true)]
    private ?string $reservationInternet = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $prices = null;

    /**
     * The lowest price to get in, read from $prices when they are set (StartingPrice): 0 for a free entry, null when
     * the text names none. The agenda filters on it.
     */
    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?float $startingPrice = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $fromData = null;

    #[ORM\Column(type: Types::STRING, length: 7, nullable: true)]
    private ?string $parserVersion = null;

    #[Vich\UploadableField(mapping: 'event_image', fileNameProperty: 'image.name', size: 'image.size', mimeType: 'image.mimeType', originalName: 'image.originalName', dimensions: 'image.dimensions')]
    #[Assert\Valid]
    #[Assert\File(maxSize: ImageFormats::MAX_SIZE)]
    #[Assert\Image(mimeTypes: ImageFormats::MIME_TYPES)]
    private ?File $imageFile = null;

    #[ORM\Embedded(class: EmbeddedFile::class)]
    private EmbeddedFile $image;

    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $imageHash = null;

    /**
     * When its images were removed on request (content removal): the image of its source is
     * never downloaded again, whatever the next imports say.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $imageRemovedAt = null;

    /**
     * When its dates, venue or status last changed, until the members following it have heard of it
     * (OutingChangeListener sets it, the run of OutingChangeNotifier that tells them clears it).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $flaggedForAlertAt = null;

    /**
     * When it first went online (imported, or published by its author): what its followers hear of
     * (App\Follow\FollowAlertSender). Put back to a draft and online again, it keeps it. Null while never online (the
     * events online before it was recorded were given their creation, Version20261126092535).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $publishedAt = null;

    /**
     * The member of its family whose picture its page shows, much larger than its own (a CDiscount poster in 2048px
     * beside Fnac's 222px): set by EventFamilyResolver, the file stays with the row it was downloaded for.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'picture_from_id', nullable: true, onDelete: 'SET NULL')]
    private ?Event $pictureFrom = null;

    #[Vich\UploadableField(mapping: 'event_image', fileNameProperty: 'imageSystem.name', size: 'imageSystem.size', mimeType: 'imageSystem.mimeType', originalName: 'imageSystem.originalName', dimensions: 'imageSystem.dimensions')]
    #[Assert\Valid]
    #[Assert\Image(maxSize: ImageFormats::MAX_SIZE, mimeTypes: ImageFormats::MIME_TYPES)]
    private ?File $imageSystemFile = null;

    #[ORM\Embedded(class: EmbeddedFile::class)]
    private EmbeddedFile $imageSystem;

    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $imageSystemHash = null;

    /**
     * Whether the event has a picture, uploaded or fetched: a VIRTUAL column the database computes from the image names,
     * for event_popular_idx to answer the highlights of the portals (e.hasImage in DQL). Never written by Doctrine, and
     * not mapped as "generated" either, which would re-read it after every insert and update of an event: it holds the
     * state of the last load. hasImage() is the live state.
     */
    #[ORM\Column(
        name: 'has_image',
        type: Types::BOOLEAN,
        insertable: false,
        updatable: false,
        columnDefinition: "TINYINT(1) GENERATED ALWAYS AS ((image_name IS NOT NULL AND image_name <> '') OR (image_system_name IS NOT NULL AND image_system_name <> '')) VIRTUAL NOT NULL",
    )]
    private bool $hasImage = false;

    #[Assert\NotBlank(message: "N'oubliez pas de nommer votre événement\u{a0}!")]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $name = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $url = null;

    /** The member who wrote it */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn]
    private ?User $user = null;

    /** Who publishes it: the members who manage it edit it. Null for an imported event */
    #[ORM\ManyToOne(targetEntity: Publisher::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Publisher $publisher = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    #[Groups(['elasticsearch:event:details'])]
    private bool $draft = false;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $tweetPostId = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $facebookEventId = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $tweetPostSystemId = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $fbPostId = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $fbPostSystemId = null;

    /**
     * @var Collection<int, UserEvent>
     */
    #[ORM\OneToMany(targetEntity: UserEvent::class, mappedBy: 'event', cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY')]
    private Collection $userEvents;

    /**
     * @var Collection<int, Comment>
     */
    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'event', cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY')]
    #[ORM\OrderBy(['createdAt' => SortDirection::Descending])]
    private Collection $comments;

    /**
     * @var Collection<int, EventTimesheet>
     */
    #[ORM\OneToMany(targetEntity: EventTimesheet::class, mappedBy: 'event', cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    #[ORM\OrderBy(['startAt' => SortDirection::Ascending])]
    private Collection $timesheets;

    #[ORM\Column(type: Types::STRING, length: 31, nullable: true)]
    private ?string $facebookOwnerId = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $fbParticipations = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $fbInterests = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $participations = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $interests = null;

    /** The approved comments, replies left out, as the event page lists them: kept by CommentCountManager */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $commentCount = 0;

    #[ORM\Column(type: Types::STRING, length: 256, nullable: true)]
    private ?string $source = null;

    #[Assert\Valid]
    #[ORM\ManyToOne(targetEntity: Place::class, cascade: ['persist'])]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['elasticsearch:event:details'])]
    private ?Place $place = null;

    private ?Reject $reject = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $archive = false;

    /**
     * When set, this event is a duplicate and should redirect to the canonical event.
     * The duplicate event is kept for SEO purposes (existing URLs continue to work).
     */
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'duplicates')]
    #[ORM\JoinColumn(name: 'duplicate_of_id', nullable: true, onDelete: 'CASCADE')]
    private ?Event $duplicateOf = null;

    /**
     * Why it redirects to $duplicateOf, when EventFamilyResolver linked them; null for a link made by hand or before
     * the identity hash, which the resolver leaves as it is.
     */
    #[ORM\Column(type: Types::STRING, length: 16, nullable: true, enumType: DuplicateReason::class)]
    private ?DuplicateReason $duplicateReason = null;

    /**
     * The rows redirecting to this event: one page with it, deleted along with it. Left behind,
     * each came back as a page of its own, until the next import elected one in place of the
     * deleted event: a takedown or an admin deletion did not hold. Removed through the entity
     * manager, each is also recorded as deleted in its exploration (EventParserDataListener),
     * so no import brings it back; the foreign key (ON DELETE CASCADE) only covers an event
     * deleted in SQL, which records nothing.
     *
     * @var Collection<int, Event>
     */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'duplicateOf', cascade: ['remove'], fetch: 'EXTRA_LAZY')]
    private Collection $duplicates;

    /**
     * Fingerprint of what makes an imported event the same event as another one of its
     * origin, regardless of when it takes place (see EventContentHasher::identity()).
     * Rows sharing it form a family: one is the canonical event, the others redirect
     * to it through $duplicateOf and lend it their timesheets (EventFamilyResolver).
     */
    #[ORM\Column(type: Types::STRING, length: 40, nullable: true)]
    private ?string $identityHash = null;

    #[Assert\NotBlank(message: 'Vous devez indiquer le lieu de votre événement')]
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $placeName = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $placeStreet = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $placeCity = null;

    #[ORM\Column(type: Types::STRING, length: 7, nullable: true)]
    #[Groups(['elasticsearch:event:details'])]
    private ?string $placePostalCode = null;

    #[ORM\Column(type: Types::STRING, length: 127, nullable: true)]
    private ?string $placeExternalId = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $placeFacebookId = null;

    private ?Reject $placeReject = null;

    private ?string $placeCountryName = null;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn]
    private ?Country $placeCountry = null;

    public bool $batchUpdate = false;

    public function __construct()
    {
        $this->startDate = AppCalendar::get()->today();
        $this->userEvents = new ArrayCollection();
        $this->comments = new ArrayCollection();
        $this->timesheets = new ArrayCollection();
        $this->themes = new ArrayCollection();
        $this->duplicates = new ArrayCollection();
        $this->image = new EmbeddedFile();
        $this->imageSystem = new EmbeddedFile();
    }

    public function shouldBeUpdated(): bool
    {
        return !$this->batchUpdate;
    }

    public function hasImage(): bool
    {
        return (null !== $this->image->getName() && '' !== $this->image->getName())
            || (null !== $this->imageSystem->getName() && '' !== $this->imageSystem->getName());
    }

    /**
     * The has_image column as of the last load of the event: stale after a change of its pictures until it is reloaded.
     */
    public function hasImageAsLoaded(): bool
    {
        return $this->hasImage;
    }

    public function getReject(): ?Reject
    {
        return $this->reject;
    }

    public function setReject(?Reject $reject): self
    {
        $this->reject = $reject;

        return $this;
    }

    public function getPlaceReject(): ?Reject
    {
        return $this->placeReject;
    }

    public function setPlaceReject(?Reject $placeReject): self
    {
        $this->placeReject = $placeReject;

        return $this;
    }

    public function isIndexable(): bool
    {
        return false === $this->draft
            && null === $this->duplicateOf;
    }

    /**
     * Published by a member on the site, not imported from a source.
     */
    public function isMemberEvent(): bool
    {
        return null === $this->fromData;
    }

    public function isAffiliate(): bool
    {
        return AffiliateParsers::isAffiliate($this->fromData);
    }

    public function getImageFile(): ?File
    {
        return $this->imageFile;
    }

    /**
     * If manually uploading a file (i.e. not using Symfony Form) ensure an instance
     * of 'UploadedFile' is injected into this setter to trigger the update. If this
     * bundle's configuration parameter 'inject_on_load' is set to 'true' this setter
     * must be able to accept an instance of 'File' as the bundle will inject one here
     * during Doctrine hydration.
     */
    public function setImageFile(?File $image = null): self
    {
        $this->imageFile = $image;

        return $this;
    }

    public function getImageSystemFile(): ?File
    {
        return $this->imageSystemFile;
    }

    /**
     * If manually uploading a file (i.e. not using Symfony Form) ensure an instance
     * of 'UploadedFile' is injected into this setter to trigger the update. If this
     * bundle's configuration parameter 'inject_on_load' is set to 'true' this setter
     * must be able to accept an instance of 'File' as the bundle will inject one here
     * during Doctrine hydration.
     */
    public function setImageSystemFile(?File $image = null): self
    {
        $this->imageSystemFile = $image;

        return $this;
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function updateEndDate(): void
    {
        $this->endDate ??= $this->startDate;
    }

    /**
     * An event saved online for the first time (an import, a member who publishes at once, a draft put online) is
     * published then.
     */
    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function stampPublication(): void
    {
        if ($this->draft) {
            return;
        }

        $this->publishedAt ??= now();
    }

    public function getLocationSlug(): ?string
    {
        if ($this->getPlace() && $this->getPlace()->getCity()) {
            return $this->getPlace()->getCity()->getSlug();
        }

        if ($this->getPlace() && $this->getPlace()->getCountry()) {
            return $this->getPlace()->getCountry()->getSlug();
        }

        return 'unknown';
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

    public function getPlaceCountryName(): ?string
    {
        return $this->placeCountryName;
    }

    public function setPlaceCountryName(?string $placeCountryName): self
    {
        $this->placeCountryName = $placeCountryName;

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

    public function setId(?int $id): self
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

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;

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

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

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

    public function getStartDate(): ?DateTimeImmutable
    {
        return $this->startDate;
    }

    public function setStartDate(?DateTimeImmutable $startDate): self
    {
        $this->startDate = UnitOfWorkOptimizer::getDateValue($this->startDate, $startDate);

        return $this;
    }

    public function getEndDate(): ?DateTimeImmutable
    {
        return $this->endDate;
    }

    public function setEndDate(?DateTimeImmutable $endDate): self
    {
        $this->endDate = UnitOfWorkOptimizer::getDateValue($this->endDate, $endDate);

        return $this;
    }

    public function getStartTime(): ?DateTimeImmutable
    {
        return $this->startTime;
    }

    public function setStartTime(?DateTimeImmutable $startTime): self
    {
        $this->startTime = UnitOfWorkOptimizer::getTimeValue($this->startTime, $startTime);

        return $this;
    }

    public function getEndTime(): ?DateTimeImmutable
    {
        return $this->endTime;
    }

    public function setEndTime(?DateTimeImmutable $endTime): self
    {
        $this->endTime = UnitOfWorkOptimizer::getTimeValue($this->endTime, $endTime);

        return $this;
    }

    public function getHours(): ?string
    {
        return $this->hours;
    }

    public function setHours(?string $hours): self
    {
        $this->hours = $hours;

        return $this;
    }

    public function getStatus(): ?EventStatus
    {
        return $this->status;
    }

    public function setStatus(?EventStatus $status): self
    {
        $this->status = $status;

        return $this;
    }

    /**
     * No longer listed by its source (EventStatus::Removed): hidden from the listings as a draft
     * would be, while its page stays open to everyone.
     */
    public function isRemovedAtSource(): bool
    {
        return EventStatus::Removed === $this->status;
    }

    /**
     * No longer listed by its source: the status says why the page is there, the draft takes the event out of the
     * listings. Whatever the source said of it before (a cancellation, its message) no longer applies.
     */
    public function markRemovedAtSource(): self
    {
        $this->status = EventStatus::Removed;
        $this->statusMessage = null;
        $this->draft = true;

        return $this;
    }

    public function getStatusMessage(): ?string
    {
        return $this->statusMessage;
    }

    public function setStatusMessage(?string $statusMessage): self
    {
        $this->statusMessage = $statusMessage;

        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): self
    {
        $this->address = $address;

        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): self
    {
        $this->type = $type;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAgendaTypes(): array
    {
        return $this->agendaTypes;
    }

    /**
     * @param list<string> $agendaTypes
     */
    public function setAgendaTypes(array $agendaTypes): self
    {
        $this->agendaTypes = $agendaTypes;

        return $this;
    }

    #[Deprecated(message: 'Use getSourceCategory() instead')]
    public function getCategoryLegacy(): ?string
    {
        return $this->categoryLegacy;
    }

    #[Deprecated(message: 'Use setSourceCategory() instead')]
    public function setCategoryLegacy(?string $category): self
    {
        $this->categoryLegacy = $category;

        return $this;
    }

    #[Deprecated(message: 'Use getThemes() instead')]
    public function getThemeLegacy(): ?string
    {
        return $this->themeLegacy;
    }

    #[Deprecated(message: 'Use setThemes() instead')]
    public function setThemeLegacy(?string $theme): self
    {
        $this->themeLegacy = $theme;

        return $this;
    }

    public function getSourceCategory(): ?Tag
    {
        return $this->sourceCategory;
    }

    public function setSourceCategory(?Tag $sourceCategory): self
    {
        $this->sourceCategory = $sourceCategory;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    /**
     * What the event is, in its search document: the filter of the agenda and the API.
     */
    #[Groups(['elasticsearch:event:details'])]
    public function getCategorySlug(): ?string
    {
        return $this->category?->value;
    }

    public function setCategory(?Category $category): self
    {
        $this->category = $category;

        return $this;
    }

    /**
     * @return Collection<int, Tag>
     */
    public function getThemes(): Collection
    {
        return $this->themes;
    }

    public function addTheme(Tag $tag): self
    {
        if (!$this->themes->contains($tag)) {
            $this->themes->add($tag);
        }

        return $this;
    }

    public function removeTheme(Tag $tag): self
    {
        $this->themes->removeElement($tag);

        return $this;
    }

    public function clearThemes(): self
    {
        $this->themes->clear();

        return $this;
    }

    public function getReservationTelephone(): ?string
    {
        return $this->reservationTelephone;
    }

    public function setReservationTelephone(?string $reservationTelephone): self
    {
        $this->reservationTelephone = $reservationTelephone;

        return $this;
    }

    public function getReservationEmail(): ?string
    {
        return $this->reservationEmail;
    }

    public function setReservationEmail(?string $reservationEmail): self
    {
        $this->reservationEmail = $reservationEmail;

        return $this;
    }

    public function getReservationInternet(): ?string
    {
        return $this->reservationInternet;
    }

    public function setReservationInternet(?string $reservationInternet): self
    {
        $this->reservationInternet = $reservationInternet;

        return $this;
    }

    public function getPrices(): ?string
    {
        return $this->prices;
    }

    public function setPrices(?string $prices): self
    {
        $this->prices = $prices;
        $this->startingPrice = StartingPrice::fromPrices($prices);

        return $this;
    }

    public function getStartingPrice(): ?float
    {
        return $this->startingPrice;
    }

    /**
     * The lowest price of its family, set by EventFamilyResolver: another source may sell the show for less.
     */
    public function setStartingPrice(?float $startingPrice): self
    {
        $this->startingPrice = $startingPrice;

        return $this;
    }

    public function getPictureFrom(): ?self
    {
        return $this->pictureFrom;
    }

    public function setPictureFrom(?self $pictureFrom): self
    {
        $this->pictureFrom = $pictureFrom;

        return $this;
    }

    /**
     * The event whose picture its page shows: a member of its family with a much larger one, else itself. Its own
     * pictures taken down on request take the borrowed one down too, and a borrowed one gone since is not shown.
     */
    public function getShownPictureEvent(): self
    {
        if (null === $this->pictureFrom || null !== $this->imageRemovedAt || !$this->pictureFrom->hasImage()) {
            return $this;
        }

        return $this->pictureFrom;
    }

    public function getFromData(): ?string
    {
        return $this->fromData;
    }

    public function setFromData(?string $fromData): self
    {
        $this->fromData = $fromData;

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

    public function getTweetPostId(): ?string
    {
        return $this->tweetPostId;
    }

    public function setTweetPostId(?string $tweetPostId): self
    {
        $this->tweetPostId = $tweetPostId;

        return $this;
    }

    public function getFacebookEventId(): ?string
    {
        return $this->facebookEventId;
    }

    public function setFacebookEventId(?string $facebookEventId): self
    {
        $this->facebookEventId = $facebookEventId;

        return $this;
    }

    public function getTweetPostSystemId(): ?string
    {
        return $this->tweetPostSystemId;
    }

    public function setTweetPostSystemId(?string $tweetPostSystemId): self
    {
        $this->tweetPostSystemId = $tweetPostSystemId;

        return $this;
    }

    public function getFbPostId(): ?string
    {
        return $this->fbPostId;
    }

    public function setFbPostId(?string $fbPostId): self
    {
        $this->fbPostId = $fbPostId;

        return $this;
    }

    public function getFbPostSystemId(): ?string
    {
        return $this->fbPostSystemId;
    }

    public function setFbPostSystemId(?string $fbPostSystemId): self
    {
        $this->fbPostSystemId = $fbPostSystemId;

        return $this;
    }

    public function getFacebookOwnerId(): ?string
    {
        return $this->facebookOwnerId;
    }

    public function setFacebookOwnerId(?string $facebookOwnerId): self
    {
        $this->facebookOwnerId = $facebookOwnerId;

        return $this;
    }

    public function getFbParticipations(): ?int
    {
        return $this->fbParticipations;
    }

    public function setFbParticipations(?int $fbParticipations): self
    {
        $this->fbParticipations = $fbParticipations;

        return $this;
    }

    public function getFbInterests(): ?int
    {
        return $this->fbInterests;
    }

    public function setFbInterests(?int $fbInterests): self
    {
        $this->fbInterests = $fbInterests;

        return $this;
    }

    public function getParticipations(): ?int
    {
        return $this->participations;
    }

    public function setParticipations(?int $participations): self
    {
        $this->participations = $participations;

        return $this;
    }

    public function getInterests(): ?int
    {
        return $this->interests;
    }

    public function setInterests(?int $interests): self
    {
        $this->interests = $interests;

        return $this;
    }

    public function getCommentCount(): int
    {
        return $this->commentCount;
    }

    public function setCommentCount(int $commentCount): self
    {
        $this->commentCount = $commentCount;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getPlaceName(): ?string
    {
        return $this->placeName;
    }

    public function setPlaceName(?string $placeName): self
    {
        $this->placeName = $placeName;

        return $this;
    }

    /**
     * The venue in one line, "Halle aux Toiles, 19 place de la Basse Vieille Tour, 76000 Rouen", what a map or a
     * calendar finds best; empty without any of them.
     */
    public function getPlaceAddress(): string
    {
        return implode(', ', array_filter(
            [$this->placeName, $this->placeStreet, trim(\sprintf('%s %s', $this->placePostalCode, $this->placeCity))],
            static fn (?string $part): bool => null !== $part && '' !== $part,
        ));
    }

    public function getPlaceStreet(): ?string
    {
        return $this->placeStreet;
    }

    public function setPlaceStreet(?string $placeStreet): self
    {
        $this->placeStreet = $placeStreet;

        return $this;
    }

    public function getPlaceCity(): ?string
    {
        return $this->placeCity;
    }

    public function setPlaceCity(?string $placeCity): self
    {
        $this->placeCity = $placeCity;

        return $this;
    }

    public function getPlacePostalCode(): ?string
    {
        return $this->placePostalCode;
    }

    public function setPlacePostalCode(?string $placePostalCode): self
    {
        $this->placePostalCode = $placePostalCode;

        return $this;
    }

    public function getPlaceExternalId(): ?string
    {
        return $this->placeExternalId;
    }

    public function setPlaceExternalId(?string $placeExternalId): self
    {
        $this->placeExternalId = $placeExternalId;

        return $this;
    }

    public function getPlaceFacebookId(): ?string
    {
        return $this->placeFacebookId;
    }

    public function setPlaceFacebookId(?string $placeFacebookId): self
    {
        $this->placeFacebookId = $placeFacebookId;

        return $this;
    }

    public function getExternalReference(): ?string
    {
        return $this->externalReference;
    }

    public function setExternalReference(?string $externalReference): self
    {
        $this->externalReference = $externalReference;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function getPublisher(): ?Publisher
    {
        return $this->publisher;
    }

    public function setPublisher(?Publisher $publisher): self
    {
        $this->publisher = $publisher;

        return $this;
    }

    /**
     * @return Collection<int, UserEvent>
     */
    public function getUserEvents(): Collection
    {
        return $this->userEvents;
    }

    public function addUserEvent(UserEvent $userEvent): self
    {
        if (!$this->userEvents->contains($userEvent)) {
            $this->userEvents[] = $userEvent;
            $userEvent->setEvent($this);
        }

        return $this;
    }

    public function removeUserEvent(UserEvent $userEvent): self
    {
        if ($this->userEvents->contains($userEvent)) {
            $this->userEvents->removeElement($userEvent);
            // set the owning side to null (unless already changed)
            if ($userEvent->getEvent() === $this) {
                $userEvent->setEvent(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Comment>
     */
    public function getComments(): Collection
    {
        return $this->comments;
    }

    public function addComment(Comment $comment): self
    {
        if (!$this->comments->contains($comment)) {
            $this->comments[] = $comment;
            $comment->setEvent($this);
        }

        return $this;
    }

    public function removeComment(Comment $comment): self
    {
        if ($this->comments->contains($comment)) {
            $this->comments->removeElement($comment);
            // set the owning side to null (unless already changed)
            if ($comment->getEvent() === $this) {
                $comment->setEvent(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, EventTimesheet>
     */
    public function getTimesheets(): Collection
    {
        return $this->timesheets;
    }

    public function addTimesheet(EventTimesheet $timesheet): self
    {
        if (!$this->timesheets->contains($timesheet)) {
            $this->timesheets[] = $timesheet;
            $timesheet->setEvent($this);
        }

        return $this;
    }

    public function removeTimesheet(EventTimesheet $timesheet): self
    {
        if ($this->timesheets->contains($timesheet)) {
            $this->timesheets->removeElement($timesheet);
            // set the owning side to null (unless already changed)
            if ($timesheet->getEvent() === $this) {
                $timesheet->setEvent(null);
            }
        }

        return $this;
    }

    public function getPlaceCountry(): ?Country
    {
        return $this->placeCountry;
    }

    public function setPlaceCountry(?Country $placeCountry): self
    {
        $this->placeCountry = $placeCountry;

        return $this;
    }

    public function getDraft(): bool
    {
        return $this->draft;
    }

    public function setDraft(bool $draft): self
    {
        $this->draft = $draft;

        return $this;
    }

    public function getArchive(): bool
    {
        return $this->archive;
    }

    public function setArchive(bool $archive): self
    {
        $this->archive = $archive;

        return $this;
    }

    public function getParserVersion(): ?string
    {
        return $this->parserVersion;
    }

    public function setParserVersion(?string $parserVersion): self
    {
        $this->parserVersion = $parserVersion;

        return $this;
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

    public function getImage(): EmbeddedFile
    {
        return $this->image;
    }

    public function setImage(EmbeddedFile $image): self
    {
        $this->image = $image;

        return $this;
    }

    public function getImageSystem(): EmbeddedFile
    {
        return $this->imageSystem;
    }

    public function setImageSystem(EmbeddedFile $imageSystem): self
    {
        $this->imageSystem = $imageSystem;

        return $this;
    }

    public function getImageHash(): ?string
    {
        return $this->imageHash;
    }

    public function setImageHash(?string $imageHash): self
    {
        $this->imageHash = $imageHash;

        return $this;
    }

    public function getImageRemovedAt(): ?DateTimeImmutable
    {
        return $this->imageRemovedAt;
    }

    public function setImageRemovedAt(?DateTimeImmutable $imageRemovedAt): self
    {
        $this->imageRemovedAt = $imageRemovedAt;

        return $this;
    }

    public function getFlaggedForAlertAt(): ?DateTimeImmutable
    {
        return $this->flaggedForAlertAt;
    }

    public function getPublishedAt(): ?DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function setPublishedAt(?DateTimeImmutable $publishedAt): self
    {
        $this->publishedAt = $publishedAt;

        return $this;
    }

    public function setFlaggedForAlertAt(?DateTimeImmutable $flaggedForAlertAt): self
    {
        $this->flaggedForAlertAt = $flaggedForAlertAt;

        return $this;
    }

    public function getImageSystemHash(): ?string
    {
        return $this->imageSystemHash;
    }

    public function setImageSystemHash(?string $imageSystemHash): self
    {
        $this->imageSystemHash = $imageSystemHash;

        return $this;
    }

    public function getPhoneContacts(): ?array
    {
        return $this->phoneContacts;
    }

    public function setPhoneContacts(?array $phoneContacts): self
    {
        $this->phoneContacts = UnitOfWorkOptimizer::getArrayValue($this->phoneContacts, $phoneContacts);

        return $this;
    }

    public function getMailContacts(): ?array
    {
        return $this->mailContacts;
    }

    public function setMailContacts(?array $mailContacts): self
    {
        $this->mailContacts = UnitOfWorkOptimizer::getArrayValue($this->mailContacts, $mailContacts);

        return $this;
    }

    public function getWebsiteContacts(): ?array
    {
        return $this->websiteContacts;
    }

    public function setWebsiteContacts(?array $websiteContacts): self
    {
        $this->websiteContacts = UnitOfWorkOptimizer::getArrayValue($this->websiteContacts, $websiteContacts);

        return $this;
    }

    public function getTicketUrl(): ?string
    {
        return $this->ticketUrl;
    }

    public function setTicketUrl(?string $ticketUrl): self
    {
        $this->ticketUrl = $ticketUrl;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getPerformers(): array
    {
        return $this->performers ?? [];
    }

    /**
     * @param list<string> $performers
     */
    public function setPerformers(array $performers): self
    {
        $this->performers = [] === $performers ? null : $performers;

        return $this;
    }

    public function getExternalOrigin(): ?string
    {
        return $this->externalOrigin;
    }

    public function setExternalOrigin(?string $externalOrigin): self
    {
        $this->externalOrigin = $externalOrigin;

        return $this;
    }

    public function isDraft(): bool
    {
        return $this->draft;
    }

    public function isArchive(): bool
    {
        return $this->archive;
    }

    /**
     * @return Collection<int, Event>
     */
    public function getDuplicates(): Collection
    {
        return $this->duplicates;
    }

    public function getDuplicateOf(): ?self
    {
        return $this->duplicateOf;
    }

    /**
     * @param DuplicateReason|null $reason why, when the resolver links them; a link made by hand has none
     */
    public function setDuplicateOf(?self $duplicateOf, ?DuplicateReason $reason = null): self
    {
        $this->duplicateOf = $duplicateOf;
        $this->duplicateReason = null === $duplicateOf ? null : $reason;

        return $this;
    }

    public function getDuplicateReason(): ?DuplicateReason
    {
        return $this->duplicateReason;
    }

    public function isDuplicate(): bool
    {
        return null !== $this->duplicateOf;
    }

    public function getCanonicalEvent(): self
    {
        return $this->duplicateOf ?? $this;
    }

    public function getIdentityHash(): ?string
    {
        return $this->identityHash;
    }

    public function setIdentityHash(?string $identityHash): self
    {
        $this->identityHash = $identityHash;

        return $this;
    }

    /**
     * The timesheets imported for this very event, as opposed to the ones it inherits
     * from the duplicate siblings of its family. This is the set an import syncs.
     *
     * @return ReadableCollection<int, EventTimesheet>
     */
    public function getOwnTimesheets(): ReadableCollection
    {
        return $this->timesheets->filter(static fn (EventTimesheet $timesheet): bool => !$timesheet->isInherited());
    }

    /**
     * The timesheets lent by the duplicate siblings of this event's family.
     *
     * @return ReadableCollection<int, EventTimesheet>
     */
    public function getInheritedTimesheets(): ReadableCollection
    {
        return $this->timesheets->filter(static fn (EventTimesheet $timesheet): bool => $timesheet->isInherited());
    }

    /**
     * Every occurrence of the event in chronological order: its timesheets, own and
     * inherited, or its date range when it has none (imported before the timesheet
     * model, or by a parser that only knows a range). One entry per session is what
     * the agenda indexes, filters and sorts on.
     *
     * @return list<EventTimesheet>
     */
    public function getSessions(): array
    {
        $sessions = $this->timesheets->toArray();
        if ([] === $sessions) {
            if (null === $this->startDate) {
                return [];
            }

            // Transient: never added to the collection, so never persisted
            $sessions = [
                new EventTimesheet()
                    ->setStartAt($this->startDate)
                    ->setEndAt($this->endDate ?? $this->startDate)
                    ->setStartTime($this->startTime)
                    ->setEndTime($this->endTime)
                    ->setHours($this->hours),
            ];
        }

        usort($sessions, static fn (EventTimesheet $a, EventTimesheet $b): int => [$a->getStartAt(), $a->getEndAt()] <=> [$b->getStartAt(), $b->getEndAt()]);

        return $sessions;
    }

    /**
     * The sessions its search document holds: all of them, or the first INDEXED_SESSIONS still running or upcoming
     * (the last ones once fewer are left), which the agenda filters and sorts on.
     *
     * @return list<EventTimesheet>
     */
    #[Groups(['elasticsearch:event:details'])]
    #[SerializedName('sessions')]
    public function getIndexedSessions(): array
    {
        $sessions = $this->getSessions();
        if (\count($sessions) <= self::INDEXED_SESSIONS) {
            return $sessions;
        }

        $today = AppCalendar::get()->today()->format('Y-m-d');
        $first = \count($sessions);
        foreach ($sessions as $index => $session) {
            if (self::sessionEndDay($session) >= $today) {
                $first = $index;
                break;
            }
        }

        return \array_slice($sessions, min($first, \count($sessions) - self::INDEXED_SESSIONS), self::INDEXED_SESSIONS);
    }

    /**
     * The session to show for the event as of a day, or within a window: the first one
     * overlapping the window, else the first one still running or upcoming on that day,
     * else the last one once they are all over.
     */
    public function getSessionFor(?DateTimeInterface $from = null, ?DateTimeInterface $to = null): ?EventTimesheet
    {
        $sessions = $this->getSessions();
        if ([] === $sessions) {
            return null;
        }

        $fromDay = ($from ?? AppCalendar::get()->today())->format('Y-m-d');
        $toDay = $to?->format('Y-m-d');

        $upcoming = array_values(array_filter($sessions, static fn (EventTimesheet $session): bool => self::sessionEndDay($session) >= $fromDay));
        foreach ($upcoming as $session) {
            if (null === $toDay || $this->sessionStartDay($session) <= $toDay) {
                return $session;
            }
        }

        return $upcoming[0] ?? $sessions[\count($sessions) - 1];
    }

    /**
     * Number of sessions still running or upcoming as of a day.
     */
    public function countUpcomingSessions(?DateTimeInterface $from = null): int
    {
        $fromDay = ($from ?? AppCalendar::get()->today())->format('Y-m-d');

        return \count(array_filter($this->getSessions(), static fn (EventTimesheet $session): bool => self::sessionEndDay($session) >= $fromDay));
    }

    private function sessionStartDay(EventTimesheet $session): string
    {
        return $session->getStartAt()?->format('Y-m-d') ?? '';
    }

    private static function sessionEndDay(EventTimesheet $session): string
    {
        return ($session->getEndAt() ?? $session->getStartAt())?->format('Y-m-d') ?? '';
    }
}
