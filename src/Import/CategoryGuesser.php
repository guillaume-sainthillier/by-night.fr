<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Import;

use App\Enum\Category;

use function Symfony\Component\String\u;

/**
 * The category an event's words name, for the events whose tags are mapped to none: most sources send no category
 * (Fnac, CDiscount, BilletsReduc and SeeTickets none at all, 2026-12), and an unmapped tag still names one ("Jazz").
 *
 * Each category scores the fields that hold one of its keywords (Category::getKeywords()): its name and its type twice,
 * its tags once. The best score wins, the first in the enum's order between equals ("Concert de Noël" is a concert).
 * The description is left out: it names the venue, the festival and the artist's past ("après une tournée de
 * concerts"), and was wrong one time in three on a sample of production's events (2026-12-07); the venue is left out of
 * the name too, which the ticketing feeds append ("Le Dîner de Cons - Théâtre de Paris").
 *
 * An event none of the keywords name takes the category of an occasion its fields name (Category::getOccasionKeywords():
 * "Village de Noël" is a celebration, "Concert de Noël" stays a concert).
 */
final class CategoryGuesser
{
    private const int NAME_WEIGHT = 2;

    private const int TYPE_WEIGHT = 2;

    private const int TAG_WEIGHT = 1;

    /** @var array<string, string>|null a regular expression of the keywords of each category, by its value */
    private ?array $patterns = null;

    /** @var array<string, string>|null a regular expression of the occasions of each category that has some, by its value */
    private ?array $occasionPatterns = null;

    /**
     * @param iterable<string> $tagNames
     */
    public function guess(?string $name, ?string $type = null, iterable $tagNames = [], ?string $venue = null): ?Category
    {
        $name = self::fold($name);
        $venue = self::fold($venue);
        if (mb_strlen(trim($venue)) >= 4) {
            $name = str_replace($venue, ' ', $name);
        }

        $tags = '';
        foreach ($tagNames as $tagName) {
            $tags .= self::fold($tagName);
        }

        $fields = [[$name, self::NAME_WEIGHT], [self::fold($type), self::TYPE_WEIGHT], [$tags, self::TAG_WEIGHT]];
        $best = null;
        $bestScore = 0;
        foreach (Category::cases() as $category) {
            $pattern = $this->pattern($category);
            $score = 0;
            foreach ($fields as [$text, $weight]) {
                if ('' !== trim($text) && 1 === preg_match($pattern, $text)) {
                    $score += $weight;
                }
            }

            if ($score > $bestScore) {
                $best = $category;
                $bestScore = $score;
            }
        }

        return $best ?? $this->guessOccasion($name . self::fold($type) . $tags);
    }

    private function guessOccasion(string $text): ?Category
    {
        if (null === $this->occasionPatterns) {
            $this->occasionPatterns = [];
            foreach (Category::cases() as $case) {
                if ([] !== $case->getOccasionKeywords()) {
                    $this->occasionPatterns[$case->value] = self::wholeWords($case->getOccasionKeywords());
                }
            }
        }

        foreach ($this->occasionPatterns as $value => $pattern) {
            if (1 === preg_match($pattern, $text)) {
                return Category::from($value);
            }
        }

        return null;
    }

    /**
     * Lower-case ASCII words between spaces: " vide grenier de l ete ".
     */
    private static function fold(?string $text): string
    {
        if (null === $text || '' === $text) {
            return '';
        }

        return ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', u($text)->ascii()->lower()->toString())) . ' ';
    }

    /**
     * Its keywords as whole words, an "s" or an "x" allowed after each.
     */
    private function pattern(Category $category): string
    {
        if (null === $this->patterns) {
            $this->patterns = [];
            foreach (Category::cases() as $case) {
                $this->patterns[$case->value] = self::wholeWords($case->getKeywords());
            }
        }

        return $this->patterns[$category->value];
    }

    /**
     * @param list<string> $keywords
     */
    private static function wholeWords(array $keywords): string
    {
        $words = array_map(static fn (string $keyword): string => preg_quote(trim(self::fold($keyword)), '/'), $keywords);

        return \sprintf('/ (?:%s)[sx]? /', implode('|', $words));
    }
}
