<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\MessageHandler;

use App\Message\PurgeCdnCachePrefix;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\Acknowledger;

/**
 * Purges every cached URL under the prefixes from the CDN, in requests of up to 100 prefixes.
 *
 * @extends AbstractCdnPurgeHandler<PurgeCdnCachePrefix>
 */
#[AsMessageHandler]
final class PurgeCdnCachePrefixHandler extends AbstractCdnPurgeHandler
{
    public function __invoke(PurgeCdnCachePrefix $message, ?Acknowledger $ack = null): mixed
    {
        return $this->purgeInBatch($message, $ack);
    }

    protected function keysOf(object $message): array
    {
        return [$message->prefix];
    }

    protected function purge(array $keys): void
    {
        $this->cdnPurger->purgePrefixes($keys);
    }

    protected function getKeysName(): string
    {
        return 'prefixes';
    }
}
