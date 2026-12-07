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
use App\Import\EventCategorizer;
use App\Repository\EventRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Gives the events the category their tags are mapped to, else the one their words name (EventCategorizer): what the
 * imports and the forms do event by event, here for the mapping changes made in the back office since. Nightly over
 * the events to come, after their tags are counted; --all over every event, a block of ids at a time. The documents of
 * the events whose category changed are refreshed; --reindex refreshes every categorized event's (once, when the
 * index got the field).
 */
#[AsCommand('app:events:categorize', 'Give the events the category of their tags, else of their words (the events to come, or --all)')]
final class EventsCategorizeCommand extends Command
{
    private const int BLOCK = 50_000;

    public function __construct(
        private readonly EventRepository $eventRepository,
        private readonly EventCategorizer $categorizer,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Every event, past ones included, not only those to come');
        $this->addOption('reindex', null, InputOption::VALUE_NONE, 'Refresh the search documents of every event with a category, changed or not');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $upcomingOnly = !$input->getOption('all');
        $maxId = $this->eventRepository->findMaxId();

        $changed = 0;
        $progress = $io->createProgressBar((int) ceil($maxId / self::BLOCK));
        for ($after = 0; $after < $maxId; $after += self::BLOCK) {
            $ids = $this->categorizer->categorize($after, $after + self::BLOCK, $upcomingOnly);
            $changed += \count($ids);
            if ($input->getOption('reindex')) {
                $ids = array_values(array_unique([...$ids, ...$this->eventRepository->findCategorizedIds($after, $after + self::BLOCK)]));
            }

            if ([] !== $ids) {
                $this->messageBus->dispatch(new RefreshEventDocuments(eventIds: $ids));
            }

            $progress->advance();
        }

        $progress->finish();
        $io->newLine(2);
        $io->success(\sprintf('%d event(s) changed category%s.', $changed, $upcomingOnly ? ' among those to come' : ''));

        return Command::SUCCESS;
    }
}
