<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Enum;

use App\Enum\Audience;
use PHPUnit\Framework\TestCase;

final class AudienceTest extends TestCase
{
    /**
     * Its values are stored on the events (Event::$agendaTypes) and indexed: the agenda types' values, kept.
     */
    public function testItsValuesAreTheAgendaTypesStored(): void
    {
        self::assertSame(['family', 'student'], array_column(Audience::cases(), 'value'));
    }

    public function testEveryAudienceHasItsWords(): void
    {
        foreach (Audience::cases() as $audience) {
            self::assertNotSame([], $audience->getTerms());
        }
    }
}
