<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\MessageHandler;

use App\Message\PurgeCdnCacheTags;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\Acknowledger;

/**
 * Purges the responses carrying the tags from the CDN, in requests of up to 100 distinct tags.
 *
 * @extends AbstractCdnPurgeHandler<PurgeCdnCacheTags>
 */
#[AsMessageHandler]
final class PurgeCdnCacheTagsHandler extends AbstractCdnPurgeHandler
{
    public function __invoke(PurgeCdnCacheTags $message, ?Acknowledger $ack = null): mixed
    {
        return $this->purgeInBatch($message, $ack);
    }

    protected function keysOf(object $message): array
    {
        return $message->tags;
    }

    protected function purge(array $keys): void
    {
        $this->cdnPurger->purgeTags($keys);
    }

    protected function getKeysName(): string
    {
        return 'tags';
    }
}
