<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Import;

use App\Entity\Event;
use App\Entity\Tag;
use App\Enum\Category;

/**
 * What an event is, from its tags as the back office maps them (Tag::$category): its source's category when that tag
 * is mapped ("Concerts live" → Concert), else the category most of its themes are mapped to, the first in the enum's
 * order between equals. When no tag is mapped ("En ville", "Brunch"), the category its words name (CategoryGuesser),
 * if any.
 *
 * EventCategorizer applies the same rule each night, for the back office's mapping changes: EventRepository's SQL for
 * the tags, then the guess. The two must agree (EventCategoryResolverTest).
 */
final readonly class EventCategoryResolver
{
    public function __construct(
        private CategoryGuesser $guesser,
    ) {
    }

    /**
     * @param iterable<Tag> $themes
     */
    public function resolve(?Tag $sourceCategory, iterable $themes): ?Category
    {
        if (null !== $sourceCategory?->getCategory()) {
            return $sourceCategory->getCategory();
        }

        $counts = [];
        foreach ($themes as $theme) {
            $category = $theme->getCategory();
            if (null !== $category) {
                $counts[$category->value] = ($counts[$category->value] ?? 0) + 1;
            }
        }

        // The most themes, the first case between equals: cases() runs in the enum's order
        $best = null;
        $bestCount = 0;
        foreach (Category::cases() as $category) {
            if (($counts[$category->value] ?? 0) > $bestCount) {
                $best = $category;
                $bestCount = $counts[$category->value];
            }
        }

        return $best;
    }

    /**
     * Its member's choice when it is a member's event and they chose one (or kept the one given), else its tags', else
     * its words'.
     */
    public function categoryOf(Event $event, ?Category $chosen): ?Category
    {
        if (null !== $chosen && $event->isMemberEvent()) {
            return $chosen;
        }

        $category = $this->resolve($event->getSourceCategory(), $event->getThemes());
        if (null !== $category) {
            return $category;
        }

        $tagNames = [];
        foreach ([$event->getSourceCategory(), ...$event->getThemes()] as $tag) {
            if (null !== $tag?->getName()) {
                $tagNames[] = $tag->getName();
            }
        }

        return $this->guesser->guess($event->getName(), $event->getType(), $tagNames, $event->getPlace()?->getName() ?? $event->getPlaceName());
    }
}
