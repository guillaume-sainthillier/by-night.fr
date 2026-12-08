<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Routing;

use App\Enum\Category;
use Stringable;

/**
 * The route requirement of the {typeSlug} of a category page (/{location}/agenda/sortir/{typeSlug}): the slugs of the
 * categories.
 */
final readonly class CategorySlugRequirement implements Stringable
{
    public function __toString(): string
    {
        return implode('|', array_map(static fn (Category $category): string => preg_quote($category->getSlug(), '#'), Category::cases()));
    }
}
