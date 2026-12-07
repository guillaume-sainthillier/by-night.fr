<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Import;

use App\Enum\Category;
use App\Repository\EventRepository;

/**
 * The nightly pass of the categories (app:events:categorize): gives the events of a block of ids what
 * EventCategoryResolver gives them at their import, for the tags mapped in the back office since, and the keywords
 * changed. An imported event follows its tags, else its words; a member's keeps what it has and is only given one when
 * it has none. Written by SQL, only where it changed.
 */
final readonly class EventCategorizer
{
    public function __construct(
        private EventRepository $eventRepository,
        private CategoryGuesser $guesser,
    ) {
    }

    /**
     * @return list<int> the events whose category changed
     */
    public function categorize(int $afterId, int $upToId, bool $upcomingOnly): array
    {
        $candidates = $this->eventRepository->findCategoryCandidates($afterId, $upToId, $upcomingOnly);
        $untagged = array_column(array_filter($candidates, static fn (array $candidate): bool => null === $candidate['tags']), 'id');
        $themes = [] === $untagged ? [] : $this->eventRepository->findThemeNamesOf($untagged);

        $changes = [];
        foreach ($candidates as $candidate) {
            $category = null !== $candidate['tags']
                ? Category::from($candidate['tags'])
                : $this->guesser->guess($candidate['name'], $candidate['type'], [...(null === $candidate['source'] ? [] : [$candidate['source']]), ...$themes[$candidate['id']] ?? []], $candidate['venue']);

            if ($category?->value !== $candidate['stored']) {
                $changes[$category->value ?? ''][] = $candidate['id'];
            }
        }

        foreach ($changes as $value => $ids) {
            $this->eventRepository->setCategory($ids, '' === $value ? null : Category::from($value));
        }

        return array_merge(...array_values($changes));
    }
}
