<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Dto;

use App\Contracts\DependencyCatalogueInterface;
use App\Contracts\DependencyObjectInterface;
use App\Contracts\DependencyRequirableInterface;
use App\Contracts\DtoEntityIdentifierResolvableInterface;
use App\Contracts\ExternalIdentifiableInterface;
use App\Contracts\InternalIdentifiableInterface;
use App\Contracts\PrefixableObjectKeyInterface;
use App\Dependency\Dependency;
use App\Dependency\DependencyCatalogue;
use App\Entity\Event;
use App\Enum\Category;
use App\Enum\EventStatus;
use App\Parser\AffiliateParsers;
use App\Picture\ImageFormats;
use App\Reject\Reject;
use App\Utils\ObjectKey;
use App\Validator\Constraints\EventConstraint;
use DateTimeImmutable;

use function Symfony\Component\Clock\now;

use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\Entity\File as EmbeddedFile;
use Vich\UploaderBundle\Mapping\Attribute\Uploadable;
use Vich\UploaderBundle\Mapping\Attribute\UploadableField;

/**
 * @implements DtoEntityIdentifierResolvableInterface<Event>
 */
#[Uploadable]
#[EventConstraint]
final class EventDto implements ExternalIdentifiableInterface, DependencyRequirableInterface, DependencyObjectInterface, InternalIdentifiableInterface, PrefixableObjectKeyInterface, DtoEntityIdentifierResolvableInterface
{
    use DtoExternalDateFilterableTrait;
    use DtoExternalIdentifiableTrait;

    public ?int $entityId = null;

    public ?UserDto $user = null;

    // For vich form upload
    public ?DateTimeImmutable $createdAt = null;

    // For vich form upload
    public ?DateTimeImmutable $updatedAt = null;

    // When used by users
    #[Assert\Valid]
    #[Assert\File(maxSize: ImageFormats::MAX_SIZE)]
    #[Assert\Image(mimeTypes: ImageFormats::MIME_TYPES)]
    #[UploadableField(mapping: 'event_image', fileNameProperty: 'image.name', size: 'image.size', mimeType: 'image.mimeType', originalName: 'image.originalName', dimensions: 'image.dimensions')]
    public ?File $imageFile = null;

    public ?EmbeddedFile $image;

    #[Assert\NotBlank(message: 'Vous devez donner une date à votre événement')]
    public ?DateTimeImmutable $startDate = null;

    public ?DateTimeImmutable $endDate = null;

    /** The time the first session starts (its date is not read), when the source gives one */
    public ?DateTimeImmutable $startTime = null;

    /** The time the last session ends (its date is not read), when the source gives one */
    public ?DateTimeImmutable $endTime = null;

    public ?string $fromData = null;

    #[Assert\NotBlank(message: "N'oubliez pas de nommer votre événement\u{a0}!")]
    #[Assert\Length(max: 255, maxMessage: "Le nom de votre événement dépasse les 255 caractères autorisés\u{a0}!")]
    public ?string $name = null;

    #[Assert\NotBlank(message: "N'oubliez pas de décrire votre événement\u{a0}!")]
    public ?string $description = null;

    // When used by parsers
    public ?string $imageUrl = null;

    public ?string $prices = null;

    public ?string $hours = null;

    public ?string $source = null;

    public ?string $ticketUrl = null;

    /** @var list<string> the headliner first */
    public array $performers = [];

    public ?string $type = null;

    public ?EventStatus $status = null;

    public ?string $statusMessage = null;

    /** The category as the source names it: the event's source category tag (Event::$sourceCategory) */
    #[Assert\Valid]
    public ?TagDto $category = null;

    /**
     * What a member says the event is (the forms, the spreadsheet), Event::$category; none from the sources, whose
     * events are given the category of their tags (EventCategoryResolver). Not part of the content hash.
     */
    public ?Category $chosenCategory = null;

    /** @var TagDto[] */
    #[Assert\Valid]
    #[Assert\All([new Assert\Type(TagDto::class)])]
    public array $themes = [];

    public ?float $latitude = null;

    public ?float $longitude = null;

    public ?string $address = null;

    /** @var string[] */
    public ?array $websiteContacts = [];

    /** @var string[] */
    public ?array $phoneContacts = [];

    /** @var string[] */
    public ?array $emailContacts = [];

    public ?PlaceDto $place = null;

    /** @var EventTimesheetDto[] */
    public array $timesheets = [];

    public ?Reject $reject = null;

    public ?string $parserVersion = null;

    public ?string $parserName = null;

    public function __construct()
    {
        $this->image = new EmbeddedFile();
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

        if (null !== $image) {
            // It is required that at least one field changes if you are using doctrine
            // otherwise the event listeners won't be called and the file is lost
            $this->updatedAt = now();
        }

        return $this;
    }

    public function isAffiliate(): bool
    {
        return AffiliateParsers::isAffiliate($this->parserName);
    }

    /**
     * {@inheritDoc}
     */
    public function getRequiredCatalogue(): DependencyCatalogueInterface
    {
        $catalogue = new DependencyCatalogue();
        if (null !== $this->place) {
            $catalogue->add(new Dependency($this->place, false));
        }

        if (null !== $this->user) {
            $catalogue->add(new Dependency($this->user));
        }

        if (null !== $this->category) {
            $catalogue->add(new Dependency($this->category, false));
        }

        foreach ($this->themes as $theme) {
            $catalogue->add(new Dependency($theme, false));
        }

        return $catalogue;
    }

    public function getKeyPrefix(): string
    {
        return Event::KEY_PREFIX;
    }

    public function getUniqueKey(): string
    {
        if (null === $this->externalId || null === $this->externalOrigin) {
            return ObjectKey::transient($this->getKeyPrefix(), $this);
        }

        return ObjectKey::external($this->getKeyPrefix(), $this->externalOrigin, $this->externalId);
    }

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
