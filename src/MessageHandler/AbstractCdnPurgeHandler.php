<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\MessageHandler;

use App\Cdn\CdnPurgeQuotaExceededException;
use App\Cdn\CloudflareCdnPurger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;
use Throwable;

/**
 * Packs the keys (paths, prefixes or tags) of consecutive messages into Cloudflare requests of at most
 * MAX_FILES_PER_REQUEST distinct keys: every request costs a token of the purge quota whatever it carries, and a key
 * queued again costs nothing in the same request. A message is acked as a whole, so its keys never straddle two
 * requests. A refusal for quota is retried once Cloudflare's quota has refilled.
 *
 * @template TMessage of object
 */
abstract class AbstractCdnPurgeHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public function __construct(
        protected readonly CloudflareCdnPurger $cdnPurger,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param TMessage $message
     *
     * @return list<string>
     */
    abstract protected function keysOf(object $message): array;

    /**
     * @param list<string> $keys distinct
     */
    abstract protected function purge(array $keys): void;

    /**
     * What the keys are, in the log of a failure: "paths", "prefixes", "tags".
     */
    abstract protected function getKeysName(): string;

    /**
     * @param TMessage $message
     */
    protected function purgeInBatch(object $message, ?Acknowledger $ack): mixed
    {
        // Send the pending keys first when this message's would overflow the request
        if (null !== $ack && \count($this->distinctKeys([...$this->jobs, [$message, $ack]])) > CloudflareCdnPurger::MAX_FILES_PER_REQUEST) {
            $this->flush(true);
        }

        return $this->handle($message, $ack);
    }

    /**
     * @param list<array{0: TMessage, 1: Acknowledger}> $jobs
     *
     * @phpstan-ignore method.unused (called by BatchHandlerTrait)
     */
    private function process(array $jobs): void
    {
        $keys = $this->distinctKeys($jobs);

        try {
            $this->purge($keys);

            foreach ($jobs as [$message, $ack]) {
                $ack->ack();
            }
        } catch (Throwable $e) {
            $this->logger->log($e instanceof CdnPurgeQuotaExceededException ? LogLevel::WARNING : LogLevel::ERROR, $e->getMessage(), [
                'exception' => $e,
                'extra' => [
                    $this->getKeysName() => $keys,
                ],
            ]);

            foreach ($jobs as [$message, $ack]) {
                $ack->nack($e);
            }
        }
    }

    /**
     * @param array<array{0: TMessage, 1: Acknowledger}> $jobs
     *
     * @return list<string>
     */
    private function distinctKeys(array $jobs): array
    {
        $keys = [];
        foreach ($jobs as [$message]) {
            foreach ($this->keysOf($message) as $key) {
                $keys[$key] = true;
            }
        }

        return array_map(strval(...), array_keys($keys));
    }

    /** @phpstan-ignore method.unused (called by BatchHandlerTrait) */
    private function getBatchSize(): int
    {
        // One batch is one Cloudflare request: a message carries at least one key, so 100 of them always fill it
        return CloudflareCdnPurger::MAX_FILES_PER_REQUEST;
    }
}
