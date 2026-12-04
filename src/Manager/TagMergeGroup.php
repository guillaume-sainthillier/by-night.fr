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
 * The spellings of one tag (TagMerger): the one kept, the most used, and those merged into it.
 */
final readonly class TagMergeGroup
{
    /**
     * @param array{id: int, name: string, slug: string, uses: int}       $kept
     * @param list<array{id: int, name: string, slug: string, uses: int}> $merged
     */
    public function __construct(
        public array $kept,
        public array $merged,
    ) {
    }

    /**
     * @return int the categories and themes the merged tags give the kept one
     */
    public function movedUses(): int
    {
        return array_sum(array_column($this->merged, 'uses'));
    }
}
