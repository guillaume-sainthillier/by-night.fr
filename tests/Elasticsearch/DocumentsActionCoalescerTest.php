<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Elasticsearch;

use App\Elasticsearch\DocumentsActionCoalescer;
use FOS\ElasticaBundle\Message\AsyncDeleteObjects;
use FOS\ElasticaBundle\Message\AsyncInsertObjects;
use FOS\ElasticaBundle\Message\AsyncReplaceObjects;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DocumentsActionCoalescerTest extends TestCase
{
    public function testTheFlushesOfABatchMakeOneMessagePerAction(): void
    {
        $messages = DocumentsActionCoalescer::coalesce([
            new AsyncInsertObjects('event', ['1', '2']),
            new AsyncReplaceObjects('event', ['10', '11']),
            new AsyncInsertObjects('event', ['3']),
            new AsyncReplaceObjects('event', ['11', '12']),
            new AsyncDeleteObjects('event', ['20']),
            new AsyncDeleteObjects('event', ['21']),
        ]);

        self::assertEquals([
            new AsyncInsertObjects('event', ['1', '2', '3']),
            new AsyncReplaceObjects('event', ['10', '11', '12']),
            new AsyncDeleteObjects('event', ['20', '21']),
        ], $messages);
    }

    public function testTheLastActionOnADocumentWins(): void
    {
        $messages = DocumentsActionCoalescer::coalesce([
            new AsyncReplaceObjects('event', ['1', '2']),
            // 1 became a draft, then was published again; 2 became a draft
            new AsyncDeleteObjects('event', ['1', '2']),
            new AsyncReplaceObjects('event', ['1']),
        ]);

        self::assertEquals([
            new AsyncReplaceObjects('event', ['1']),
            new AsyncDeleteObjects('event', ['2']),
        ], $messages);
    }

    public function testAnInsertedDocumentReplacedNextIsInserted(): void
    {
        $messages = DocumentsActionCoalescer::coalesce([
            new AsyncInsertObjects('event', ['1']),
            new AsyncReplaceObjects('event', ['1', '2']),
        ]);

        self::assertEquals([
            new AsyncInsertObjects('event', ['1']),
            new AsyncReplaceObjects('event', ['2']),
        ], $messages);
    }

    public function testTheOtherMessagesKeepTheirPlace(): void
    {
        $first = new stdClass();
        $last = new stdClass();

        $messages = DocumentsActionCoalescer::coalesce([
            $first,
            new AsyncReplaceObjects('event', ['1']),
            new AsyncReplaceObjects('user', ['5']),
            $last,
            new AsyncReplaceObjects('event', ['2']),
        ]);

        self::assertEquals([
            $first,
            new AsyncReplaceObjects('event', ['1', '2']),
            new AsyncReplaceObjects('user', ['5']),
            $last,
        ], $messages);
        self::assertSame($first, $messages[0]);
        self::assertSame($last, $messages[3]);
    }
}
