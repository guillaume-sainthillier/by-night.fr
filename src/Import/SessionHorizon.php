<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Import;

use DateTimeInterface;
use Silarhi\TimeBundle\Calendar\AppCalendar;

/**
 * The last day an imported event's sessions may start: the 31st of December three years after this one, or after the
 * year of its first session when it starts later.
 *
 * Some producers repeat a schedule until 2100, their way of saying "permanent": a DATAtourisme record lists 11,576
 * evenings up to 2100-12-30, which its family lent to the Fnac page of the same show, past the 10,000 nested sessions
 * an event's search document can hold. 120,000 sessions of production started in 2029 or later (2026-12-05).
 *
 * The horizon moves once a year, not daily: an event is fingerprinted once cleaned (AbstractParser::publish()), and a
 * horizon moving with each import would change the fingerprint of every such event, saved again each time, its
 * followers told its dates changed.
 */
final class SessionHorizon
{
    public const int YEARS = 3;

    /**
     * @return string the last day, Y-m-d
     */
    public static function of(DateTimeInterface $firstDay, ?DateTimeInterface $today = null): string
    {
        $today ??= AppCalendar::get()->today();

        return \sprintf('%d-12-31', max((int) $firstDay->format('Y'), (int) $today->format('Y')) + self::YEARS);
    }
}
