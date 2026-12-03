<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Enum;

use SortDirection;

/**
 * The direction of a list sorted on one of its columns, as its URL (`?direction=`) and a stored preference write it.
 */
enum SortOrder: string
{
    case Asc = 'asc';
    case Desc = 'desc';

    public function reverse(): self
    {
        return self::Asc === $this ? self::Desc : self::Asc;
    }

    public function toDirection(): SortDirection
    {
        return self::Asc === $this ? SortDirection::Ascending : SortDirection::Descending;
    }
}
