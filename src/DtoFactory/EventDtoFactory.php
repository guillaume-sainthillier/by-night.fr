<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\DtoFactory;

use App\Dto\CityDto;
use App\Dto\CountryDto;
use App\Dto\EventDto;
use App\Dto\EventTimesheetDto;
use App\Dto\PlaceDto;
use App\Dto\TagDto;
use App\Dto\UserDto;
use App\Entity\Event;

/**
 * The edit page of the personal space binds its form to this DTO, then EventEntityFactory writes
 * every field of it back onto the event: a field left out here is erased by any edit.
 */
final class EventDtoFactory
{
    public function create(Event $entity): EventDto
    {
        $event = new EventDto();
        $event->fromData = $entity->getFromData();
        $event->source = $entity->getSource();
        $event->ticketUrl = $entity->getTicketUrl();
        $event->performers = $entity->getPerformers();
        $event->entityId = $entity->getId();
        $event->externalId = $entity->getExternalId();
        $event->externalOrigin = $entity->getExternalOrigin();
        $event->externalUpdatedAt = $entity->getExternalUpdatedAt();
        $event->startDate = clone $entity->getStartDate();
        $event->endDate = clone $entity->getEndDate();
        $event->startTime = $entity->getStartTime();
        $event->endTime = $entity->getEndTime();
        $event->createdAt = clone $entity->getCreatedAt();
        $event->updatedAt = clone $entity->getUpdatedAt();
        $event->imageFile = $entity->getImageFile();
        $event->image = $entity->getImage();
        $event->imageUrl = $entity->getUrl();
        // No parser version: the Firewall then judges the edit again instead of skipping it as
        // unchanged, which the content hash alone would do for a new picture. The next import
        // of the event puts the version back.
        $event->address = $entity->getAddress();
        foreach ($entity->getThemes() as $theme) {
            $event->themes[] = TagDto::fromEntity($theme);
        }

        // A member names what their event is from the categories' list now: the category they typed before, a tag,
        // becomes one of its themes. A source keeps its own
        $sourceCategory = $entity->getSourceCategory();
        if (null !== $sourceCategory && $entity->isMemberEvent()) {
            if (!$entity->getThemes()->contains($sourceCategory)) {
                $event->themes[] = TagDto::fromEntity($sourceCategory);
            }
        } elseif (null !== $sourceCategory) {
            $event->category = TagDto::fromEntity($sourceCategory);
        }

        $event->chosenCategory = $entity->getCategory();

        $event->name = $entity->getName();
        $event->type = $entity->getType();
        $event->description = $entity->getDescription();
        $event->hours = $entity->getHours();
        $event->prices = $entity->getPrices();
        $event->status = $entity->getStatus();
        $event->statusMessage = $entity->getStatusMessage();
        $event->emailContacts = $entity->getMailContacts();
        $event->phoneContacts = $entity->getPhoneContacts();
        $event->websiteContacts = $entity->getWebsiteContacts();
        $event->latitude = $entity->getLatitude();
        $event->longitude = $entity->getLongitude();

        $place = new PlaceDto();
        $place->name = $entity->getPlaceName();
        $place->street = $entity->getPlaceStreet();
        $place->externalId = $entity->getPlaceExternalId();
        $place->externalOrigin = $entity->getExternalOrigin();

        $city = new CityDto();
        $city->name = $entity->getPlaceCity();
        $city->postalCode = $entity->getPlacePostalCode();

        if (null !== $entity->getUser()) {
            $user = new UserDto();
            $user->entityId = $entity->getUser()->getId();
            $event->user = $user;
        }

        // The event's copy of its venue's country is missing on older rows: the venue's own then, or the form would
        // send no country and the firewall turn the event down
        $placeCountry = $entity->getPlaceCountry() ?? $entity->getPlace()?->getCountry();
        if (null !== $placeCountry) {
            $country = new CountryDto();
            $country->entityId = $placeCountry->getId();
            $country->code = $placeCountry->getId();

            $city->country = $country;
            $place->country = $country;
        }

        $place->city = $city;

        $event->place = $place;

        // Map the event's own timesheets to the DTO: the ones inherited from duplicate
        // siblings are rebuilt by EventFamilyResolver, not round-tripped through a DTO
        foreach ($entity->getOwnTimesheets() as $timesheetEntity) {
            $timesheetDto = new EventTimesheetDto();
            $timesheetDto->startAt = $timesheetEntity->getStartAt() ? clone $timesheetEntity->getStartAt() : null;
            $timesheetDto->endAt = $timesheetEntity->getEndAt() ? clone $timesheetEntity->getEndAt() : null;
            $timesheetDto->startTime = $timesheetEntity->getStartTime();
            $timesheetDto->endTime = $timesheetEntity->getEndTime();
            $timesheetDto->hours = $timesheetEntity->getHours();

            $event->timesheets[] = $timesheetDto;
        }

        return $event;
    }
}
