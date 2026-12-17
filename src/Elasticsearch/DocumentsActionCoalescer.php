<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Elasticsearch;

use FOS\ElasticaBundle\Message\AsyncDeleteObjects;
use FOS\ElasticaBundle\Message\AsyncInsertObjects;
use FOS\ElasticaBundle\Message\AsyncReplaceObjects;
use LogicException;

/**
 * Folds the Elasticsearch messages of a transaction into one message per index and action.
 *
 * Every flush of an import batch has FOSElastica's async listener send its own insert, replace and delete messages,
 * each costing its worker a few queries to load the documents again. Their handler indexes what the database holds
 * when it runs, so only the last action on a document matters: a deletion after an indexing wins, an indexing after a
 * deletion (the event became indexable again) wins, and an insertion stays one when the document is replaced next.
 */
final class DocumentsActionCoalescer
{
    private const string INSERT = 'insert';
    private const string REPLACE = 'replace';
    private const string DELETE = 'delete';

    /**
     * @param object[] $messages
     *
     * @return object[] the other messages in their order, each index's actions where its first one was
     */
    public static function coalesce(array $messages): array
    {
        /** @var array<string, array<array-key, array{string, string|bool}>> $documents by index, then by document id: its last action and, for a deletion, its routing */
        $documents = [];
        /** @var list<object|string> $coalesced an index's name holds the place of its actions */
        $coalesced = [];

        foreach ($messages as $message) {
            if (!self::isDocumentsAction($message)) {
                $coalesced[] = $message;

                continue;
            }

            $indexName = $message->getIndexName();
            if (!isset($documents[$indexName])) {
                $documents[$indexName] = [];
                $coalesced[] = $indexName;
            }

            [$action, $routing] = match (true) {
                $message instanceof AsyncInsertObjects => [self::INSERT, false],
                $message instanceof AsyncReplaceObjects => [self::REPLACE, false],
                $message instanceof AsyncDeleteObjects => [self::DELETE, $message->getRouting()],
            };

            foreach ($message->getIdentifiers() as $id) {
                $previous = $documents[$indexName][$id][0] ?? null;
                if (self::REPLACE === $action && self::INSERT === $previous) {
                    continue;
                }

                $documents[$indexName][$id] = [$action, $routing];
            }
        }

        $result = [];
        foreach ($coalesced as $message) {
            if (\is_object($message)) {
                $result[] = $message;

                continue;
            }

            array_push($result, ...self::buildMessages($message, $documents[$message]));
        }

        return $result;
    }

    /**
     * @phpstan-assert-if-true AsyncInsertObjects|AsyncReplaceObjects|AsyncDeleteObjects $message
     */
    private static function isDocumentsAction(object $message): bool
    {
        return $message instanceof AsyncInsertObjects || $message instanceof AsyncReplaceObjects || $message instanceof AsyncDeleteObjects;
    }

    /**
     * @param array<array-key, array{string, string|bool}> $documents
     *
     * @return list<AsyncInsertObjects|AsyncReplaceObjects|AsyncDeleteObjects>
     */
    private static function buildMessages(string $indexName, array $documents): array
    {
        /** @var array<string, array{string, string|bool, list<string>}> $groups by action and routing */
        $groups = [];
        foreach ($documents as $id => [$action, $routing]) {
            $key = $action . ' ' . json_encode($routing);
            $groups[$key] ??= [$action, $routing, []];
            $groups[$key][2][] = (string) $id;
        }

        $messages = [];
        foreach ($groups as [$action, $routing, $ids]) {
            $messages[] = match ($action) {
                self::INSERT => new AsyncInsertObjects($indexName, $ids),
                self::REPLACE => new AsyncReplaceObjects($indexName, $ids),
                self::DELETE => new AsyncDeleteObjects($indexName, $ids, $routing),
                default => throw new LogicException('This code should not be reached!'),
            };
        }

        return $messages;
    }
}
