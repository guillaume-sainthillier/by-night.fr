<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Command;

use App\Elasticsearch\Message\RefreshEventDocuments;
use App\Import\SessionHorizon;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One shot: drops the sessions stored past their event's horizon (SessionHorizon), as the imports now do, own or lent
 * by a family, then ends each event with its last session left and refreshes its search document.
 *
 * By SQL: no outing alert (the dates the producers wrote until 2100 were none), and the next import of these records
 * finds its sessions as it now cleans them. Previews by default, writes with --apply.
 */
#[AsCommand('app:events:drop-far-sessions', 'Drop the sessions stored past their event\'s horizon (preview by default, --apply to write)')]
final class EventsDropFarSessionsCommand extends Command
{
    private const int CHUNK_SIZE = 1000;

    public function __construct(
        private readonly Connection $connection,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Write the changes. Without it the command only prints what it would do');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');

        $horizons = $this->findHorizons();
        $eventIds = array_merge(...array_values($horizons));
        $sessions = 0;
        foreach ($horizons as $horizon => $ids) {
            foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
                $sessions += $this->countFarSessions($chunk, $horizon);
            }
        }

        $io->section(\sprintf('%d session(s) of %d event(s) past their horizon', $sessions, \count($eventIds)));
        if (!$apply) {
            $io->note('Preview only, nothing was written: re-run with --apply.');

            return Command::SUCCESS;
        }

        foreach ($horizons as $horizon => $ids) {
            foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
                $this->connection->transactional(function () use ($chunk, $horizon): void {
                    $this->connection->executeStatement('DELETE FROM event_timesheet WHERE event_id IN (:ids) AND start_at > :horizon', ['ids' => $chunk, 'horizon' => $horizon], ['ids' => ArrayParameterType::INTEGER]);
                    $this->connection->executeStatement(
                        'UPDATE `event` SET end_date = (SELECT MAX(COALESCE(t.end_at, t.start_at)) FROM event_timesheet t WHERE t.event_id = `event`.id) WHERE id IN (:ids)',
                        ['ids' => $chunk],
                        ['ids' => ArrayParameterType::INTEGER],
                    );
                });
            }
        }

        if ([] !== $eventIds) {
            $this->messageBus->dispatch(new RefreshEventDocuments(eventIds: $eventIds));
        }

        $io->success(\sprintf('%d session(s) dropped, %d event(s) ending with their last session left, their documents queued for a refresh.', $sessions, \count($eventIds)));

        return Command::SUCCESS;
    }

    /**
     * The events with a session past their horizon, by horizon.
     *
     * @return array<string, list<int>>
     */
    private function findHorizons(): array
    {
        // No event's horizon comes before this year's: only the events with a session past it may have one past theirs
        $earliest = SessionHorizon::of(new DateTimeImmutable());
        $rows = $this->connection->fetchAllAssociative(
            'SELECT event_id, MIN(start_at) AS first_day, MAX(start_at) AS last_day FROM event_timesheet GROUP BY event_id HAVING MAX(start_at) > :earliest',
            ['earliest' => $earliest],
        );

        $horizons = [];
        foreach ($rows as $row) {
            $horizon = SessionHorizon::of(new DateTimeImmutable((string) $row['first_day']));
            if (substr((string) $row['last_day'], 0, 10) > $horizon) {
                $horizons[$horizon][] = (int) $row['event_id'];
            }
        }

        return $horizons;
    }

    /**
     * @param list<int> $eventIds
     */
    private function countFarSessions(array $eventIds, string $horizon): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM event_timesheet WHERE event_id IN (:ids) AND start_at > :horizon',
            ['ids' => $eventIds, 'horizon' => $horizon],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }
}
