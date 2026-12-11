<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Utils;

use App\Utils\LocalPath;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LocalPathTest extends TestCase
{
    #[TestWith(['/toulouse/soiree/concert--12#participer'])]
    #[TestWith(['/'])]
    public function testAPathOfTheSiteIsLocal(string $path): void
    {
        self::assertTrue(LocalPath::isLocal($path));
    }

    #[TestWith(['https://evil.example/'])]
    #[TestWith(['//evil.example/'])]
    #[TestWith(['/\\evil.example/'])]
    #[TestWith(["/toulouse\r\nLocation: https://evil.example/"])]
    #[TestWith(['toulouse'])]
    #[TestWith([''])]
    public function testAnotherHostIsNot(string $path): void
    {
        self::assertFalse(LocalPath::isLocal($path));
    }

    public function testAPathMayHaveToBeInAPartOfTheSite(): void
    {
        self::assertTrue(LocalPath::isLocal('/espace-perso/organisateurs/le-bikini/evenements', '/espace-perso/'));
        self::assertFalse(LocalPath::isLocal('/toulouse', '/espace-perso/'));
        self::assertFalse(LocalPath::isLocal('/espace-perso/\\evil.example', '/espace-perso/'));
    }
}
