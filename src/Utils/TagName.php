<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Utils;

use function Symfony\Component\String\u;

/**
 * The name a category or a theme is shown under, and the key its spellings share.
 *
 * The sources and the members name the same tag many ways: "Concert" and "Concerts", "hip hop", "hip-hop" and
 * "Hip hop....", "Soirée clubbing" and "Soirée / Clubbing". In December 2026, 476 of the 3,710 tags of production fell
 * into 217 such groups, and nearly a thousand were written in lower case or capitals, or ended with dots.
 */
final class TagName
{
    /** The small words a key leaves out: "Arts de rue" is "Arts de la rue" */
    private const array STOP_WORDS = ['de', 'du', 'des', 'la', 'le', 'les', 'l', 'd', 'et', 'a', 'au', 'aux', 'en', 'un', 'une', 'pour', 'par', 'sur'];

    /** A word of capitals longer than this is lowered ("SPORTS", "ANIMATION"), not an acronym ("EDM", "RNB", "DJ") */
    private const int ACRONYM_MAX_LETTERS = 4;

    /**
     * The name as shown: no stray punctuation around it ("Rock ...", "¨Punk", "“VICE CITY”", "dancehall)"), single
     * spaces, and a capital first letter where the name has none ("hip hop", "théâtre"). A single word of capitals is
     * lowered ("SPORTS"); several are kept, a venue's season names a place the case alone cannot tell ("SAISON DU TNT"
     * would become "Saison du tnt").
     */
    public static function normalize(string $name): string
    {
        // Unicode spaces too: sources pad names with no-break spaces ("Humour\u{A0}")
        $name = trim((string) preg_replace('/[\s\p{Zs}]+/u', ' ', $name));
        // Dots, dashes, quotes and bullets around the name; a closing parenthesis only when none opens
        $name = (string) preg_replace('/^[\s¨"“”«»‘’\'*•·.,;:\/|_\-–—]+/u', '', $name);
        $name = (string) preg_replace('/[\s"“”«»‘’*•·.…,;:\/|_\-–—]+$/u', '', $name);
        if (!str_contains($name, '(')) {
            $name = rtrim($name, ') ');
        }

        $letters = (string) preg_replace('/\P{L}/u', '', $name);
        if ('' === $letters) {
            return $name;
        }

        if (mb_strtolower($letters) === $letters) {
            return self::capitalize($name);
        }

        if (mb_strtoupper($letters) === $letters && mb_strlen($letters) > self::ACRONYM_MAX_LETTERS && !preg_match('/[\s\-\/\']/u', $name)) {
            return self::capitalize(mb_strtolower($name));
        }

        return $name;
    }

    /**
     * Whether the name names something: a department ("66"), a year, a phone number or a dash does not, nor do the
     * decades a source listed alone ("80 90 2000"). In December 2026, 14 such tags of production were on 70 events.
     */
    public static function isMeaningful(string $name): bool
    {
        return 1 === preg_match('/\p{L}/u', $name);
    }

    /**
     * The key the spellings of a tag share: no accents, case, punctuation, small words nor plural ("Concerts",
     * "concert", "CONCERT..." and "Concert" are "concert"; "Arts de la rue" and "Arts de rue" are "art rue"). Two names
     * MySQL's collation holds equal (CollationKey) always share it, so the unique index on tag.name never sees two of
     * them from one batch.
     */
    public static function key(string $name): string
    {
        $text = u($name)->ascii()->lower()->replace('&', ' et ')->toString();
        $words = preg_split('/[^a-z0-9]+/', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if ([] === $words) {
            // Nothing but punctuation or signs: the name itself, as the collation compares it
            return '=' . CollationKey::of(trim($name));
        }

        $kept = array_values(array_diff($words, self::STOP_WORDS));
        if ([] === $kept) {
            // A name of small words only ("Le", "En")
            $kept = $words;
        }

        return implode(' ', array_map(self::singular(...), $kept));
    }

    private static function singular(string $word): string
    {
        // "concerts", "jeux", "feux", "chateaux"; not "bus", "jazz", "dress"
        if (\strlen($word) > 3 && (str_ends_with($word, 'x') || (str_ends_with($word, 's') && !str_ends_with($word, 'ss')))) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    private static function capitalize(string $name): string
    {
        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }
}
