<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Manager;

use App\Dto\EventDto;
use App\Dto\UserDto;
use App\DtoFactory\EventDtoFactory;
use App\Entity\Comment;
use App\Entity\Event;
use App\Entity\Publisher;
use App\Entity\User;
use App\Handler\DoctrineEventHandler;
use App\Picture\EventProfilePicture;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Clock\ClockInterface;
use Vich\UploaderBundle\Entity\File as EmbeddedFile;

/**
 * The events members publish from their personal space, as one of the publishers they manage. They are saved through
 * the import pipeline like any other (DoctrineEventHandler), then given what only a member's event has: its draft
 * state, and on creation its publisher, its author's participation and first comment.
 *
 * DoctrineEventHandler clears the entity manager: the event and its author are taken back by reference afterwards.
 */
final readonly class MemberEventPublisher
{
    public function __construct(
        private DoctrineEventHandler $doctrineEventHandler,
        private EntityManagerInterface $entityManager,
        private EventParticipationManager $eventParticipationManager,
        private EventDtoFactory $eventDtoFactory,
        private EventProfilePicture $eventProfilePicture,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The event a member starts filling in.
     */
    public function createDto(User $author): EventDto
    {
        $userDto = new UserDto();
        $userDto->entityId = $author->getId();

        $dto = new EventDto();
        $dto->user = $userDto;

        return $dto;
    }

    /**
     * A new event filled in as one of the publisher's (its "Dupliquer"), for an event alike, on other dates mostly: the
     * same content, venue, sessions and picture, without what makes the event itself (its id, source, reference,
     * status, statistics). Its picture is copied through the download of the imported ones (EventImageDownloader).
     */
    public function createCopyDto(Event $event, User $author): EventDto
    {
        $dto = $this->eventDtoFactory->create($event);
        $dto->entityId = null;
        $dto->externalId = null;
        $dto->externalOrigin = null;
        $dto->externalUpdatedAt = null;
        $dto->fromData = null;
        $dto->source = null;
        $dto->createdAt = null;
        $dto->updatedAt = null;
        $dto->status = null;
        $dto->statusMessage = null;
        $dto->user = $this->createDto($author)->user;

        $dto->imageFile = null;
        $dto->image = new EmbeddedFile();
        $hasPicture = null !== $event->getImage()->getName() || null !== $event->getImageSystem()->getName();
        $dto->imageUrl = $hasPicture ? $this->eventProfilePicture->getOriginalPicture($event, own: true) : $event->getUrl();

        return $dto;
    }

    /**
     * Saves a new event of the member as the publisher, the member going, with their first comment if they wrote one.
     *
     * @param EventDto $dto an event of createDto()
     */
    public function create(EventDto $dto, Publisher $publisher, bool $draft, ?string $comment): Event
    {
        $this->doctrineEventHandler->handleOne($dto);

        $event = $this->getEvent($dto);
        $event->setDraft($draft);

        $author = $this->entityManager->getReference(User::class, $dto->user?->entityId ?? throw new LogicException('The event has no author.'));
        $event->setPublisher($this->entityManager->getReference(Publisher::class, $publisher->getId()));
        if (null !== $comment && '' !== trim($comment)) {
            $this->entityManager->persist(new Comment()->setComment($comment)->setEvent($event)->setUser($author));
        }

        // Flushes the draft state and the comment along
        $this->eventParticipationManager->participate($author, $event, true);

        return $event;
    }

    /**
     * Saves the member's changes: the draft button takes the event off the site, the publish button puts a draft online.
     * An imported event changed by its member is dated as changed now, as a change of its source would be.
     */
    public function update(EventDto $dto, bool $draft): Event
    {
        if (null !== $dto->externalId) {
            $dto->externalUpdatedAt = $this->clock->now();
        }

        $this->doctrineEventHandler->handleOne($dto);

        $event = $this->getEvent($dto);
        $event->setDraft($draft);

        $this->entityManager->flush();

        return $event;
    }

    /**
     * Saves a batch of a member's imported events (App\Transfer\Import\EventImportRunner) in one go through the
     * pipeline, and gives each what only a member's event has: a new one is the import's publisher's, a draft unless
     * the file says otherwise, and its author goes; a changed one keeps its draft state unless the file says otherwise.
     * Both take the member's reference.
     *
     * In the pipeline's transaction: a batch that fails leaves nothing behind, never a new event online without its
     * publisher (out of its member's reach).
     *
     * @param list<array{dto: EventDto, new: bool, draft: ?bool, reference: ?string}> $items
     *
     * @return list<?int> the saved event of each item, null for one the pipeline turned down
     */
    public function saveImported(User $author, Publisher $publisher, array $items): array
    {
        foreach ($items as $item) {
            if (!$item['new'] && null !== $item['dto']->externalId) {
                $item['dto']->externalUpdatedAt = $this->clock->now();
            }
        }

        $ids = [];
        $this->doctrineEventHandler->handleMany(array_column($items, 'dto'), function () use ($author, $publisher, $items, &$ids): void {
            $ids = $this->completeImported($author, $publisher, $items);
        });

        return $ids;
    }

    /**
     * Gives the imported events, just saved by the pipeline, what only a member's event has.
     *
     * @param list<array{dto: EventDto, new: bool, draft: ?bool, reference: ?string}> $items
     *
     * @return list<?int>
     */
    private function completeImported(User $author, Publisher $publisher, array $items): array
    {
        $author = $this->entityManager->getReference(User::class, $author->getId());
        $publisher = $this->entityManager->getReference(Publisher::class, $publisher->getId());
        $ids = [];
        $created = [];
        foreach ($items as $item) {
            $dto = $item['dto'];
            if (null === $dto->entityId || !($dto->reject?->isValid() ?? true) || !($dto->place?->reject?->isValid() ?? true)) {
                $ids[] = null;

                continue;
            }

            $event = $this->getEvent($dto);
            $draft = $item['new'] ? ($item['draft'] ?? true) : $item['draft'];
            if (null !== $draft) {
                $event->setDraft($draft);
            }

            if (null !== $item['reference']) {
                $event->setExternalReference($item['reference']);
            }

            if ($item['new']) {
                $event->setPublisher($publisher);
                $created[] = $event;
            }

            $ids[] = $dto->entityId;
        }

        $this->entityManager->flush();
        foreach ($created as $event) {
            $this->eventParticipationManager->participate($author, $event, true);
        }

        return $ids;
    }

    private function getEvent(EventDto $dto): Event
    {
        return $this->entityManager->getReference(Event::class, $dto->entityId ?? throw new LogicException('The event was not saved.'));
    }
}
