<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Utils;

use App\Utils\TextFolder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TextFolderTest extends TestCase
{
    #[TestWith(['Élysée Montmartre', 'elysee montmartre'])]
    #[TestWith(['ŒUVRE Ça', 'oeuvre ca'])]
    #[TestWith(['Москва', 'moskva'])]
    public function testATextIsFoldedToLowerCaseAscii(string $text, string $folded): void
    {
        self::assertSame($folded, TextFolder::fold($text));
    }

    #[TestWith(['concerts', 'concert'])]
    #[TestWith(['jeux', 'jeu'])]
    #[TestWith(['bus', 'bus'])]
    #[TestWith(['jazz', 'jazz'])]
    #[TestWith(['dress', 'dress'])]
    #[TestWith(['fitness', 'fitness'])]
    public function testAWordIsPutInTheSingular(string $word, string $singular): void
    {
        self::assertSame($singular, TextFolder::singular($word));
    }
}
