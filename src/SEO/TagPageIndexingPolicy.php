<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\SEO;

/**
 * Decides which tag pages ("/toulouse/agenda/tag/jazz--17") search engines may index and the sitemap submits.
 *
 * Every tag of an event to come gave its city a page: 11,308 of them in production on 2026-12-04, two thirds listing a
 * single event and 88% three or fewer, while all the tag pages together earned 91 of the site's 32.7K search clicks in
 * 16 months. Thin pages by the thousand, which Google crawls instead of the event pages that bring 92% of the clicks:
 * the pages listing fewer events than this are `noindex, follow` (their links to the events still count) and left out
 * of the sitemap.
 */
final readonly class TagPageIndexingPolicy
{
    /** The events a tag page lists before it is indexed */
    public const int MIN_EVENTS = 4;

    /**
     * @param int $events the events the page lists, or the city's events to come with the tag (the sitemap)
     */
    public function isIndexable(int $events): bool
    {
        return $events >= self::MIN_EVENTS;
    }
}
