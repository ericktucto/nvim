<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Saca una descripción corta del README de un plugin: el primer párrafo de
 * prosa, sin títulos, badges, imágenes, tablas, listas ni bloques de código.
 */
final class ReadmeSummary
{
    /** Nombres de README en orden de preferencia (comparación sin mayúsculas). */
    private const array CANDIDATES = ['readme.md', 'readme.markdown', 'readme.txt', 'readme', 'readme.rst'];

    /** Ruta del README de $dir, o null si no tiene. */
    public static function find(string $dir): ?string
    {
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if (is_file("{$dir}/{$entry}")) {
                $files[strtolower($entry)] = $entry;
            }
        }

        foreach (self::CANDIDATES as $candidate) {
            if (isset($files[$candidate])) {
                return "{$dir}/{$files[$candidate]}";
            }
        }

        // README-algo.md (p. ej. fzf-lua solo trae README-Win.md en algunos casos)
        foreach ($files as $lower => $entry) {
            if (str_starts_with($lower, 'readme')) {
                return "{$dir}/{$entry}";
            }
        }

        return null;
    }

    public static function firstParagraph(string $markdown): ?string
    {
        // con /u, un byte inválido hace fallar a preg_*: se reemplaza antes
        if (!mb_check_encoding($markdown, 'UTF-8')) {
            $markdown = mb_scrub($markdown, 'UTF-8');
        }

        // comentarios HTML (pueden ocupar varias líneas)
        $text = preg_replace('/<!--.*?-->/su', '', $markdown) ?? $markdown;
        // bloques de código
        $text = preg_replace('/^(```|~~~).*?^\1[^\n]*$/msu', '', $text) ?? $text;
        // títulos HTML (a veces en varias líneas) y bloques plegados
        $text = preg_replace('/<(h[1-6]|details|picture)\b[^>]*>.*?<\/\1>/siu', '', $text) ?? $text;

        $paragraph = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);

            // <p align="center">Texto</p> → Texto; una línea solo de etiquetas → vacía
            if (str_starts_with($line, '<')) {
                $line = trim(strip_tags($line));
            }

            // un "# Título" largo suele ser la descripción (p. ej. nvim-tree)
            if ($paragraph === [] && preg_match('/^#\s+(.+)$/u', $line, $m) === 1 && self::words($m[1]) >= 5) {
                return self::inline($m[1]);
            }

            if ($line === '' || self::isNoise($line)) {
                if ($paragraph === []) {
                    continue;
                }

                $summary = self::inline(implode(' ', $paragraph));
                if (self::words($summary) >= 3) {
                    return $summary;
                }

                // muy corto (el nombre del plugin, "Automatic updates"…): sigue buscando
                $paragraph = [];
                continue;
            }

            $paragraph[] = $line;
        }

        $summary = self::inline(implode(' ', $paragraph));

        return self::words($summary) >= 3 ? $summary : null;
    }

    /** Corta $text a $max caracteres sin partir palabras. */
    public static function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '…';
    }

    private static function isNoise(string $line): bool
    {
        return str_starts_with($line, '#')                       // títulos
            || preg_match('/^[=\-]{3,}$/u', $line) === 1           // subrayado de títulos / separadores
            || str_starts_with($line, '|')                       // tablas
            || str_starts_with($line, '>')                       // citas (suelen ser avisos)
            || preg_match('/^([-*+]|\d+[.)])\s/u', $line) === 1    // listas
            || preg_match('#^https?://\S+$#u', $line) === 1        // una URL suelta (videos, demos)
            || preg_match_all('/\s[•·|]\s/u', $line) >= 2         // menús: Quickstart • Install • …
            || self::onlyBadgesOrImages($line);
    }

    private static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), flags: PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** Línea hecha solo de imágenes / badges (`![..](..)`, `[![..](..)](..)`). */
    private static function onlyBadgesOrImages(string $line): bool
    {
        $rest = preg_replace('/\[!\[[^\]]*\]\([^)]*\)\]\([^)]*\)|!\[[^\]]*\]\([^)]*\)|!\[[^\]]*\]\[[^\]]*\]/u', '', $line) ?? $line;

        return $rest !== $line && trim($rest) === '';
    }

    /** Quita el formato en línea de markdown y HTML. */
    private static function inline(string $text): string
    {
        $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $text) ?? $text;     // imágenes
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $text) ?? $text;  // [texto](url)
        $text = preg_replace('/\[([^\]]+)\]\[[^\]]*\]/u', '$1', $text) ?? $text; // [texto][ref]
        $text = preg_replace('/\s*\[\^[^\]]+\]/u', '', $text) ?? $text;          // notas al pie [^1]
        $text = preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!|])/u', '$1', $text) ?? $text; // escapes \*
        $text = strip_tags($text);
        $text = preg_replace('/(\*\*|__)(.+?)\1/u', '$2', $text) ?? $text;       // negrita
        $text = preg_replace('/(?<![\w*])([*_])(?!\s)(.+?)(?<!\s)\1(?![\w*])/u', '$2', $text) ?? $text; // cursiva
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}
