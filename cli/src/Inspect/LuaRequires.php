<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Encuentra los `require` de un archivo Lua o Vim (análisis estático).
 *
 * Reconoce require("x"), require('x'), require "x", require 'x', require [[x]]
 * y pcall(require, "x"). Ignora las líneas comentadas y los comentarios al final
 * de la línea; un require con el nombre en una variable no se puede ver.
 *
 * `soft` marca los require que no hacen falta para cargar el archivo: los de
 * pcall (opcionales a propósito) y los que están indentados, que casi siempre
 * viven dentro de una función (integraciones que solo corren si las usas).
 */
final class LuaRequires
{
    private const string REQUIRE = '/\brequire\s*\(?\s*(?:"([\w.\-]+)"|\'([\w.\-]+)\'|\[\[([\w.\-]+)\]\])/';
    private const string PCALL = '/\bpcall\s*\(\s*require\s*,\s*(?:"([\w.\-]+)"|\'([\w.\-]+)\')/';

    /**
     * @param 'lua'|'vim' $language
     * @return list<array{module: string, line: int, soft: bool}>
     */
    public static function parse(string $source, string $language = 'lua'): array
    {
        $requires = [];

        foreach (self::codeLines($source, $language) as $number => $line) {
            $nested = preg_match('/^\s/', $line) === 1;

            foreach ([self::REQUIRE => false, self::PCALL => true] as $pattern => $optional) {
                preg_match_all($pattern, $line, $matches, PREG_SET_ORDER);
                foreach ($matches as $m) {
                    $module = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
                    if ($module !== '') {
                        $requires[] = ['module' => $module, 'line' => $number, 'soft' => $optional || $nested];
                    }
                }
            }
        }

        return $requires;
    }

    /**
     * Las líneas de código sin comentarios, numeradas desde 1. Las líneas que
     * quedan vacías se omiten.
     *
     * @param 'lua'|'vim' $language
     * @return array<int, string>
     */
    public static function codeLines(string $source, string $language = 'lua'): array
    {
        $lines = [];
        $inBlockComment = false;

        foreach (preg_split('/\R/', $source) ?: [] as $i => $line) {
            if ($language === 'lua') {
                [$line, $inBlockComment] = self::stripLuaComments($line, $inBlockComment);
            } elseif (preg_match('/^\s*"/', $line) === 1) {
                continue; // comentario de Vim
            }

            if (trim($line) !== '') {
                $lines[$i + 1] = $line;
            }
        }

        return $lines;
    }

    /**
     * 'vim' para .vim, 'lua' para el resto.
     *
     * @return 'lua'|'vim'
     */
    public static function language(string $file): string
    {
        return str_ends_with(strtolower($file), '.vim') ? 'vim' : 'lua';
    }

    /**
     * Quita los comentarios Lua de una línea (`-- …` y bloques `--[[ … ]]`).
     * Aproximado: no distingue un "--" dentro de un string.
     *
     * @return array{0: string, 1: bool} [código, sigue dentro de un bloque]
     */
    private static function stripLuaComments(string $line, bool $inBlock): array
    {
        $code = '';
        $rest = $line;

        while ($rest !== '') {
            if ($inBlock) {
                $end = preg_match('/\]=*\]/', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] + strlen($m[0][0]) : null;
                if ($end === null) {
                    return [$code, true];
                }
                $rest = substr($rest, $end);
                $inBlock = false;
                continue;
            }

            $start = strpos($rest, '--');
            if ($start === false) {
                return [$code . $rest, false];
            }

            $code .= substr($rest, 0, $start);
            $after = substr($rest, $start + 2);

            if (preg_match('/^\[=*\[/', $after, $m) === 1) {
                $rest = substr($after, strlen($m[0]));
                $inBlock = true;
                continue;
            }

            return [$code, false];
        }

        return [$code, $inBlock];
    }
}
