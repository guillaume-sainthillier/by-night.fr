<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Utils;

use Transliterator;

/**
 * The forms of a text two spellings share, to compare them: the words of a spreadsheet's header or cell, of a venue,
 * of an event's name, of a tag.
 */
final class TextFolder
{
    private static ?Transliterator $transliterator = null;

    /**
     * In lower-case ASCII, whatever its accents and script: "Élysée Montmartre" is "elysee montmartre".
     */
    public static function fold(string $text): string
    {
        self::$transliterator ??= Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        $ascii = self::$transliterator?->transliterate($text);

        return \is_string($ascii) ? $ascii : mb_strtolower($text);
    }

    /**
     * A folded word in the singular, as French mostly writes its plural: "concerts", "jeux", "feux" lose their last
     * letter; "bus", "jazz", "dress" and the words of 3 letters keep it.
     */
    public static function singular(string $word): string
    {
        if (\strlen($word) > 3 && (str_ends_with($word, 'x') || (str_ends_with($word, 's') && !str_ends_with($word, 'ss')))) {
            return substr($word, 0, -1);
        }

        return $word;
    }
}
