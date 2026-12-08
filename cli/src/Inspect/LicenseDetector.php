<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Reconoce las licencias más comunes por su texto.
 */
final class LicenseDetector
{
    /** Ruta del archivo de licencia de $dir, o null si no tiene. */
    public static function find(string $dir): ?string
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if (preg_match('/^(licen[cs]e|copying|unlicense)(\.(md|txt|markdown|rst))?$/i', $entry) === 1 && is_file("{$dir}/{$entry}")) {
                return "{$dir}/{$entry}";
            }
        }

        return null;
    }

    /** Identificador SPDX, o null si no lo reconoce. */
    public static function detect(string $text): ?string
    {
        $t = strtolower(preg_replace('/\s+/', ' ', $text) ?? $text);

        return match (true) {
            str_contains($t, 'this is free and unencumbered software released into the public domain') => 'Unlicense',
            str_contains($t, 'mozilla public license') && str_contains($t, '2.0') => 'MPL-2.0',
            str_contains($t, 'apache license') && str_contains($t, 'version 2.0') => 'Apache-2.0',
            str_contains($t, 'gnu lesser general public license') => 'LGPL' . self::gplVersion($t),
            str_contains($t, 'gnu affero general public license') => 'AGPL' . self::gplVersion($t),
            str_contains($t, 'gnu general public license') => 'GPL' . self::gplVersion($t),
            str_contains($t, 'permission is hereby granted, free of charge') => 'MIT',
            str_contains($t, 'redistribution and use in source and binary forms') => str_contains($t, 'neither the name')
                || str_contains($t, 'the names of its contributors') ? 'BSD-3-Clause' : 'BSD-2-Clause',
            str_contains($t, 'permission to use, copy, modify, and/or distribute this software for any purpose') => 'ISC',
            str_contains($t, 'do what the fuck you want to') => 'WTFPL',
            str_contains($t, 'vim license') => 'Vim',
            default => null,
        };
    }

    private static function gplVersion(string $text): string
    {
        return match (true) {
            str_contains($text, 'version 3') => '-3.0',
            str_contains($text, 'version 2.1') => '-2.1',
            str_contains($text, 'version 2') => '-2.0',
            default => '',
        };
    }
}
