<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\MessageHandler;

use App\Message\PurgeCdnCacheUrl;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\Acknowledger;

/**
 * Purges the files of the bucket from the CDN, in requests of up to 100 paths.
 *
 * @extends AbstractCdnPurgeHandler<PurgeCdnCacheUrl>
 */
#[AsMessageHandler]
final class PurgeCdnCacheUrlHandler extends AbstractCdnPurgeHandler
{
    public function __invoke(PurgeCdnCacheUrl $message, ?Acknowledger $ack = null): mixed
    {
        return $this->purgeInBatch($message, $ack);
    }

    protected function keysOf(object $message): array
    {
        return [$message->path];
    }

    protected function purge(array $keys): void
    {
        $this->cdnPurger->purge($keys);
    }

    protected function getKeysName(): string
    {
        return 'paths';
    }
}
