<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Utils;

use App\Utils\CollationKey;
use App\Utils\TagName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The spellings of production's tags (December 2026): "hip hop", "Hip hop....", "Concerts", "SPORTS", "“VICE CITY”".
 */
final class TagNameTest extends TestCase
{
    #[DataProvider('names')]
    public function testANameIsShownWithoutItsStrayPunctuationAndWithACapital(string $name, string $shown): void
    {
        self::assertSame($shown, TagName::normalize($name));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'lower case' => ['hip hop', 'Hip hop'];
        yield 'accented first letter' => ['église', 'Église'];
        yield 'trailing dots' => ['Hip hop....', 'Hip hop'];
        yield 'trailing ellipsis' => ['SPECTACLES…', 'Spectacles'];
        yield 'spaced dots' => ['Rock ...', 'Rock'];
        yield 'stray diaeresis' => ['¨Punk', 'Punk'];
        yield 'quotes around' => ['“VICE CITY”', 'VICE CITY'];
        yield 'parenthesis without its opening' => ['dancehall)', 'Dancehall'];
        yield 'parenthesis kept with its opening' => ['Les Jardins (49)', 'Les Jardins (49)'];
        yield 'no-break and double spaces' => ["Musique  du\u{A0}monde\u{A0}", 'Musique du monde'];
        yield 'one word of capitals' => ['SPORTS', 'Sports'];
        yield 'an acronym' => ['EDM', 'EDM'];
        yield 'several words of capitals, a name the case cannot tell' => ['SAISON DU TNT', 'SAISON DU TNT'];
        yield 'mixed case kept' => ['RnB', 'RnB'];
        yield 'already fine' => ['Musique classique', 'Musique classique'];
    }

    /**
     * @param list<string> $spellings
     */
    #[DataProvider('spellings')]
    public function testTheSpellingsOfATagShareItsKey(array $spellings): void
    {
        self::assertCount(1, array_unique(array_map(TagName::key(...), $spellings)), implode(', ', $spellings));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function spellings(): iterable
    {
        yield 'plural' => [['Concert', 'Concerts', 'CONCERTS...']];
        yield 'plural in x' => [['Feu d\'artifice', 'Feux d\'artifice']];
        yield 'punctuation' => [['Soirée clubbing', 'Soirée - Clubbing', 'Soirée / Clubbing', 'Soirées clubbing']];
        yield 'hyphen and dots' => [['hip hop', 'hip-hop', 'Hip hop....']];
        yield 'small words' => [['Arts de rue', 'Arts de la rue']];
        yield 'ampersand' => [['Foires & salons', 'Foire et salon']];
        yield 'accents and case' => [['Théâtre', 'THEATRE', 'theatre']];
    }

    #[DataProvider('differentTags')]
    public function testDifferentTagsKeepDifferentKeys(string $one, string $other): void
    {
        self::assertNotSame(TagName::key($one), TagName::key($other));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function differentTags(): iterable
    {
        yield 'a word more' => ['Théâtre', 'Théâtre de rue'];
        yield 'thé is no stop word' => ['Salon', 'Salon de thé'];
        yield 'short words keep their s' => ['Bus', 'Bu'];
        yield 'double s' => ['Jazz', 'Jaz'];
    }

    /**
     * The unique index on tag.name holds these names equal: the provider must file them under one key, or an import
     * naming both would INSERT the second one and fail.
     */
    #[DataProvider('collationEqualNames')]
    public function testNamesTheCollationHoldsEqualShareTheirKey(string $one, string $other): void
    {
        self::assertSame(CollationKey::of($one), CollationKey::of($other), 'the premise');
        self::assertSame(TagName::key($one), TagName::key($other));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function collationEqualNames(): iterable
    {
        yield 'case and accents' => ['Théâtre', 'THEATRE'];
        yield 'ligature' => ['Œuvre', 'oeuvre'];
        yield 'sharp s' => ['Straße', 'strasse'];
        yield 'trailing no-break space' => ["Humour\u{A0}", 'Humour'];
    }

    #[DataProvider('meaningless')]
    public function testANameWithoutALetterNamesNothing(string $name): void
    {
        self::assertFalse(TagName::isMeaningful($name));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function meaningless(): iterable
    {
        yield 'a department' => ['66'];
        yield 'a year' => ['2018'];
        yield 'a phone number' => ['0696733948'];
        yield 'decades alone' => ['80 90 2000'];
        yield 'a dash' => ['-'];
    }

    public function testANameWithALetterNamesSomething(): void
    {
        self::assertTrue(TagName::isMeaningful('Années 80'));
        self::assertTrue(TagName::isMeaningful('Hip-hop 80-90\'s'));
        self::assertTrue(TagName::isMeaningful('Été'));
    }

    public function testANameOfSignsOnlyKeepsAKeyOfItsOwn(): void
    {
        self::assertNotSame('', TagName::key('!!!'));
        self::assertNotSame(TagName::key('!!!'), TagName::key('???'));
    }
}
