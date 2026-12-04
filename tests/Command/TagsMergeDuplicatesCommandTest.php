<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Command;

use App\Factory\EventFactory;
use App\Factory\TagFactory;
use App\Tests\AppKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TagsMergeDuplicatesCommandTest extends AppKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $concert = TagFactory::createOne(['name' => 'Concert']);
        EventFactory::createMany(2, ['category' => $concert, 'themes' => []]);
        EventFactory::createOne(['category' => TagFactory::createOne(['name' => 'Concerts']), 'themes' => []]);
        TagFactory::createOne(['name' => 'théâtre']);
    }

    public function testThePreviewListsWithoutWriting(): void
    {
        $display = $this->doRunCommand([]);

        self::assertStringContainsString('1 group(s) of spellings, 1 tag(s) to merge, 1 category or theme link(s) to move', $display);
        self::assertStringContainsString('Concerts', $display);
        self::assertStringContainsString('Théâtre', $display);
        self::assertStringContainsString('Preview only', $display);
        self::assertSame(1, TagFactory::count(['name' => 'Concerts']));
    }

    public function testApplyMergesAndRenames(): void
    {
        self::assertStringContainsString('1 tag(s) merged', $this->doRunCommand(['--apply' => true]));

        self::assertSame(0, TagFactory::count(['name' => 'Concerts']));
        self::assertSame(3, EventFactory::count(['category' => TagFactory::find(['name' => 'Concert'])]));
        self::assertSame('Théâtre', TagFactory::find(['slug' => 'theatre'])->getName());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function doRunCommand(array $input): string
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:tags:merge-duplicates'));
        $tester->execute($input);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        return $tester->getDisplay();
    }
}
