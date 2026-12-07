<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Enum;

use App\Enum\AgendaType;
use App\Enum\Category;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CategoryTest extends TestCase
{
    /**
     * The icons are rendered from the SVG files of assets/icons: a name without its file breaks the page.
     */
    #[DataProvider('categories')]
    public function testEveryCategoryHasItsIconFile(Category $category): void
    {
        [$set, $name] = explode(':', $category->getIcon());

        self::assertFileExists(\sprintf('%s/assets/icons/%s/%s.svg', \dirname(__DIR__, 2), $set, $name));
    }

    #[DataProvider('categories')]
    public function testEveryCategoryIsNamedAndTyped(Category $category): void
    {
        self::assertNotSame('', $category->getName());
        self::assertNotSame('', $category->getLabel());
        self::assertMatchesRegularExpression('/^(?:[A-Z][A-Za-z]*)?Event$|^Festival$/', $category->getSchemaType());
        self::assertNotSame([], $category->getTerms());
        self::assertMatchesRegularExpression('/^[a-z]+$/', $category->getSlug(), 'A route segment');
    }

    /**
     * The categories are to take over the agenda types' pages: the first five keep their URLs, labels, icons and
     * words, and lead the menu.
     */
    public function testTheAgendaTypesAreItsFirstFive(): void
    {
        $firsts = \array_slice(Category::cases(), 0, \count(AgendaType::cases()));

        foreach (AgendaType::cases() as $i => $type) {
            self::assertSame($type->getSlug(), $firsts[$i]->getSlug());
            self::assertSame($type->getLabel(), $firsts[$i]->getLabel());
            self::assertSame($type->getIcon(), $firsts[$i]->getIcon());
            self::assertSame($type->getTerms(), $firsts[$i]->getTerms());
        }

        self::assertSame($firsts, array_values(array_filter(Category::cases(), static fn (Category $category): bool => $category->isInMenu())));
    }

    /**
     * The migration maps the tags by category value: a value no case has would be read back as an error.
     */
    public function testTheTagsAreMappedToExistingCategories(): void
    {
        // Migrations are not autoloaded: the file, then its mapping by name
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261204193443.php';
        $tags = \constant('DoctrineMigrations\\Version20261204193443::TAGS');
        self::assertIsArray($tags);

        foreach (array_keys($tags) as $value) {
            self::assertNotNull(Category::tryFrom($value), $value);
        }
    }

    /**
     * The spreadsheet's "Catégorie" cell: its name, its page's name or its slug, however typed.
     */
    #[DataProvider('names')]
    public function testACategoryIsFoundByAnyOfItsNames(string $typed, ?Category $category): void
    {
        self::assertSame($category, Category::fromName($typed));
    }

    /**
     * @return iterable<string, array{string, Category|null}>
     */
    public static function names(): iterable
    {
        yield 'its name' => ['Concert', Category::Concert];
        yield 'its page name' => ['Concerts', Category::Concert];
        yield 'its slug, no accent' => ['theatre', Category::Theatre];
        yield 'capitals and accents' => ['THÉÂTRE', Category::Theatre];
        yield 'a page name of several words' => ['sorties en famille', Category::Family];
        yield 'a tag, not a category' => ['Brunch', null];
        yield 'nothing' => ['', null];
    }

    /**
     * @return iterable<string, array{Category}>
     */
    public static function categories(): iterable
    {
        foreach (Category::cases() as $category) {
            yield $category->value => [$category];
        }
    }
}
