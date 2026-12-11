<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Utils;

/**
 * A path a request names to be led back to ("_target_path"), checked before a redirect follows it: a page of this site
 * only, never another host.
 */
final class LocalPath
{
    /**
     * Starts with one slash: "//evil.example" and "/\evil.example" are another host for the browsers, and a control
     * character could cut the Location header.
     *
     * @param string $prefix the part of the site it must be in ("/espace-perso/"), the whole site by default
     */
    public static function isLocal(string $path, string $prefix = '/'): bool
    {
        return str_starts_with($path, $prefix)
            && !str_starts_with($path, '//')
            && !str_contains($path, '\\')
            && 0 === preg_match('/[\x00-\x1F\x7F]/', $path);
    }
}
