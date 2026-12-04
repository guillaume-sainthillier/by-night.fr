<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Command;

use App\Manager\TagMergeGroup;
use App\Manager\TagMerger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Merges the spellings of each tag into the most used one, names the tags as the imports now do and removes those
 * without a letter, which the imports now refuse (TagMerger). One shot: to remove once run in production. Previews by
 * default, writes with --apply; a run again only does what is left.
 */
#[AsCommand('app:tags:merge-duplicates', 'Merge the spellings of each tag, normalize the names, remove those without a letter (preview by default, --apply to write)')]
final class TagsMergeDuplicatesCommand extends Command
{
    private const int PREVIEW_RENAMES = 30;

    public function __construct(
        private readonly TagMerger $tagMerger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Write the merges and the names. Without it the command only prints what it would do');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $plan = $this->tagMerger->plan();

        $io->section(\sprintf('%d group(s) of spellings, %d tag(s) to merge, %d category or theme link(s) to move', \count($plan->merges), \count($plan->mergedIds()), $plan->movedUses()));
        $merges = $plan->merges;
        usort($merges, static fn (TagMergeGroup $a, TagMergeGroup $b): int => $b->movedUses() <=> $a->movedUses());
        $io->table(['Kept', 'Merged into it'], array_map(static fn (TagMergeGroup $group): array => [
            \sprintf('%s #%d (%d)', $group->kept['name'], $group->kept['id'], $group->kept['uses']),
            implode(' | ', array_map(static fn (array $tag): string => \sprintf('%s #%d (%d)', $tag['name'], $tag['id'], $tag['uses']), $group->merged)),
        ], $merges));

        $io->section(\sprintf('%d tag name(s) to normalize', \count($plan->renames)));
        $io->table(['Name', 'Becomes'], array_map(static fn (array $rename): array => [$rename['from'], $rename['to']], \array_slice($plan->renames, 0, self::PREVIEW_RENAMES, true)));

        $io->section(\sprintf('%d tag(s) without a letter to remove from their events', \count($plan->removals)));
        $io->table(['Name', 'Events'], array_map(static fn (array $tag): array => [\sprintf('%s #%d', $tag['name'], $tag['id']), $tag['uses']], $plan->removals));

        if (!$input->getOption('apply')) {
            $io->note('Preview only: run again with --apply to write.');

            return Command::SUCCESS;
        }

        $this->tagMerger->apply($plan);
        $io->success(\sprintf('%d tag(s) merged, %d renamed, %d removed. The events that changed tag are re-indexed by the workers; the counts of events to come follow at the next app:events:count-upcoming.', \count($plan->mergedIds()), \count($plan->renames), \count($plan->removals)));

        return Command::SUCCESS;
    }
}
