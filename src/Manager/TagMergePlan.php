<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Manager;

/**
 * What TagMerger writes: the tags merged, the names changed, the key of every tag kept, and the tags removed.
 */
final readonly class TagMergePlan
{
    /**
     * @param list<TagMergeGroup>                                         $merges
     * @param array<int, array{from: string, to: string}>                 $renames  the tags kept whose name changes, by id
     * @param array<int, string>                                          $keys     the key of every tag kept, by id
     * @param list<array{id: int, name: string, slug: string, uses: int}> $removals the tags without a letter ("66", "-")
     */
    public function __construct(
        public array $merges,
        public array $renames,
        public array $keys,
        public array $removals = [],
    ) {
    }

    /**
     * @return list<int>
     */
    public function mergedIds(): array
    {
        return array_merge(...array_map(static fn (TagMergeGroup $group): array => array_column($group->merged, 'id'), $this->merges));
    }

    public function movedUses(): int
    {
        return array_sum(array_map(static fn (TagMergeGroup $group): int => $group->movedUses(), $this->merges));
    }
}
