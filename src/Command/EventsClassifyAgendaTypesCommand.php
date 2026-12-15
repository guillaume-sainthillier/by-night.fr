<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Command;

use App\Elasticsearch\AgendaTypeClassifier;
use Silarhi\TimeBundle\Calendar\AppCalendar;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Finds the audiences of each event to come (Audience), which the pages of Famille and Étudiant and their counts read.
 * Scheduled on the host once a day, after the night's imports; the async worker re-indexes the events it changed.
 */
#[AsCommand('app:events:classify-agenda-types', 'Store the audiences of every event to come (daily)')]
final class EventsClassifyAgendaTypesCommand extends Command
{
    public function __construct(
        private readonly AgendaTypeClassifier $classifier,
        private readonly AppCalendar $calendar,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $written = $this->classifier->refresh($this->calendar->today());

        $io->success(\sprintf('Agenda types of %d events updated.', $written));

        return Command::SUCCESS;
    }
}
