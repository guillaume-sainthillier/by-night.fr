<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Enum;

use App\Enum\AudiencePeriod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class AudiencePeriodTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testThePeriodEndsTodayOnTheClock(): void
    {
        self::mockTime('2026-03-27 18:30:00');

        $range = AudiencePeriod::Last7Days->range();

        self::assertSame('2026-03-21 00:00', $range->from->format('Y-m-d H:i'));
        self::assertSame('2026-03-27 00:00', $range->to?->format('Y-m-d H:i'));
    }
}
