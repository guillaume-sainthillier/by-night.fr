<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Import;

use App\Enum\Category;
use App\Import\CategoryGuesser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The category an event's words name, from the events of production (2026-12).
 */
final class CategoryGuesserTest extends TestCase
{
    /**
     * @param list<string> $tags
     */
    #[DataProvider('provideEvents')]
    public function testTheCategoryTheWordsName(?Category $expected, string $name, ?string $type = null, array $tags = [], ?string $venue = null): void
    {
        self::assertSame($expected, new CategoryGuesser()->guess($name, $type, $tags, $venue));
    }

    /**
     * @return iterable<string, array{0: Category|null, 1: string, 2?: string|null, 3?: list<string>, 4?: string|null}>
     */
    public static function provideEvents(): iterable
    {
        yield 'a word of the name' => [Category::Concert, 'Concert de Ste Cécile (Provins)'];
        yield 'whatever the case, accents or plural' => [Category::Market, 'MARCHÉS DES CRÉATEURS'];
        yield 'a phrase' => [Category::Market, 'Vide-grenier de la Saint-Jean'];
        yield 'the first of the enum between equals' => [Category::Concert, 'Concert de Noël à la cathédrale'];
        yield 'a longer phrase names the more precise category' => [Category::Show, 'Comédie musicale : Mamma Mia'];
        yield 'the type' => [Category::Comedy, 'Umbrella comedy x Monkey pigalle', 'Humour'];
        yield 'the name and the type outweigh a tag' => [Category::Theatre, 'Le Bourgeois gentilhomme, pièce de Molière', null, ['Danse']];
        yield 'an unmapped tag' => [Category::Concert, 'Keziah Jones', null, ['Jazz']];
        yield 'not a word inside another' => [null, "L'univers de Monet : dialogues contemporains"];
        yield 'a tour is not a concert' => [null, 'Audrey Vernon - Comment épouser un milliardaire 2 - Tournée'];
        yield 'the venue the name is written with' => [Category::Comedy, 'Greg Duth - Coquilles - Théâtre de la Gaîté', 'Humour', [], 'Théâtre de la Gaîté'];
        yield 'nothing said' => [null, 'Le chevalier de Saint-George'];
        yield 'an occasion, when no keyword names the event' => [Category::Celebration, 'Village de Noël de la Villette'];
        yield 'an occasion in the tags' => [Category::Celebration, 'La crèche vivante', null, ['Noël']];
        yield 'New Year' => [Category::Celebration, 'Dîner de la Saint-Sylvestre'];
        yield 'an occasion never outweighs a keyword' => [Category::Market, 'Marché de Noël', null, ['Noël']];
        yield 'not even in the tags of a workshop' => [Category::Workshop, 'Atelier : cartes de Noël', null, ['Noël', 'Arts et traditions populaires']];
    }
}
