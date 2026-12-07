<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\SEO;

use App\Entity\Event;
use App\Utils\SessionHours;
use DateTimeInterface;
use IntlDateFormatter;

final readonly class EventSEO
{
    public function __construct(private EventIndexingPolicy $indexingPolicy)
    {
    }

    /**
     * Whether search engines should index the event page (see EventIndexingPolicy).
     */
    public function isIndexable(Event $event): bool
    {
        return $this->indexingPolicy->isIndexable($event);
    }

    public function hasEnded(Event $event): bool
    {
        return $this->indexingPolicy->hasEnded($event);
    }

    public function getEventDescription(Event $event): string
    {
        $description = \sprintf('Découvrez %s.', $event->getName());

        if ($event->getPlaceName() && $event->getPlaceCity()) {
            $description .= \sprintf(' %s, %s.',
                $event->getPlaceName(),
                $event->getPlaceCity()
            );
        }

        $description .= \sprintf(' %s.', ucfirst($this->getEventDateTime($event)));

        $tagNames = $this->getTagNames($event);
        if ([] !== $tagNames) {
            $description .= \sprintf(' %s.', implode(', ', $tagNames));
        }

        if ($event->getFbParticipations() + $event->getFbInterests() > 50) {
            $description .= \sprintf(' %d personnes intéressées.', $event->getFbParticipations() + $event->getFbInterests());
        }

        return $description;
    }

    public function getEventDateTime(Event $event): string
    {
        $datetime = $this->getEventDate($event);

        $hours = SessionHours::ofEvent($event);
        if (null !== $hours) {
            $datetime .= \sprintf(' - %s', $hours);
        }

        return trim($datetime);
    }

    public function getEventDate(Event $event): string
    {
        // Two DateTime objects hydrated from the same day are never identical (===): compare the days
        if (!$event->getEndDate() || $event->getStartDate()?->format('Y-m-d') === $event->getEndDate()->format('Y-m-d')) {
            return \sprintf('le %s',
                $this->formatDate($event->getStartDate(), IntlDateFormatter::FULL, IntlDateFormatter::NONE)
            );
        }

        return \sprintf('du %s au %s',
            $this->formatDate($event->getStartDate(), IntlDateFormatter::FULL, IntlDateFormatter::NONE),
            $this->formatDate($event->getEndDate(), IntlDateFormatter::FULL, IntlDateFormatter::NONE)
        );
    }

    private function formatDate(DateTimeInterface $date, int $dateFormat, int $timeFormat): string
    {
        $formatter = IntlDateFormatter::create(null, $dateFormat, $timeFormat);

        return $formatter->format($date->getTimestamp());
    }

    public function getEventFullTitle(Event $event): ?string
    {
        $title = $this->getEventShortTitle($event);

        if ($event->getPlaceName()) {
            $title .= \sprintf(' - %s', $event->getPlaceName());
        }

        return $title;
    }

    public function getEventShortTitle(Event $event): ?string
    {
        $shortTitle = $event->getName();
        $statusLabel = $this->getStatusLabel($event);
        if (null !== $statusLabel) {
            return \sprintf('[%s] %s', $statusLabel, $shortTitle);
        }

        return $shortTitle;
    }

    private function getStatusLabel(Event $event): ?string
    {
        // Prefer custom status message if set
        if (null !== $event->getStatusMessage() && '' !== $event->getStatusMessage()) {
            return $event->getStatusMessage();
        }

        // Fall back to enum label
        return $event->getStatus()?->getLabel();
    }

    /**
     * @return string[]
     */
    private function getTagNames(Event $event): array
    {
        $tagNames = [];

        if (null !== $event->getSourceCategory()) {
            $tagNames[] = $event->getSourceCategory()->getName();
        }

        foreach ($event->getThemes() as $tag) {
            $tagNames[] = $tag->getName();
        }

        return $tagNames;
    }
}
