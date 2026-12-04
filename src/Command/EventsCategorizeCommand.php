<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Command;

use App\Repository\EventRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gives the events the category their tags are mapped to (EventRepository::categorize()): what the imports and the
 * forms do event by event, here for the mapping changes made in the back office since. Nightly over the events to
 * come; --all over every event, once after the categories came (2026-12, about 10M events, a block of ids at a time).
 */
#[AsCommand('app:events:categorize', 'Give the events the category their tags are mapped to (the events to come, or --all)')]
final class EventsCategorizeCommand extends Command
{
    private const int BLOCK = 50_000;

    public function __construct(
        private readonly EventRepository $eventRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Every event, past ones included, not only those to come');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $upcomingOnly = !$input->getOption('all');
        $maxId = $this->eventRepository->findMaxId();

        $changed = 0;
        $progress = $io->createProgressBar((int) ceil($maxId / self::BLOCK));
        for ($after = 0; $after < $maxId; $after += self::BLOCK) {
            $changed += $this->eventRepository->categorize($after, $after + self::BLOCK, $upcomingOnly);
            $progress->advance();
        }

        $progress->finish();
        $io->newLine(2);
        $io->success(\sprintf('%d event(s) changed category%s.', $changed, $upcomingOnly ? ' among those to come' : ''));

        return Command::SUCCESS;
    }
}
