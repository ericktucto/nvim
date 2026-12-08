<?php

declare(strict_types=1);

use Stix\Inspect\LuaRequires;

function modules(string $source, string $language = 'lua'): array
{
    return array_map(static fn (array $r): string => $r['module'], LuaRequires::parse($source, $language));
}

it('reconoce todas las formas de require', function (string $source, array $expected) {
    expect(modules($source))->toBe($expected);
})->with([
    'paréntesis y comillas dobles' => ['local a = require("gitsigns")', ['gitsigns']],
    'comillas simples' => ["local a = require('nui.popup')", ['nui.popup']],
    'sin paréntesis' => ['require "stixcode.core"', ['stixcode.core']],
    'string largo' => ['require [[lualine]]', ['lualine']],
    'pcall' => ['local ok, x = pcall(require, "dap")', ['dap']],
    'varios en una línea' => ['local a, b = require("a"), require("b.c")', ['a', 'b.c']],
    'con guiones' => ['require("git-conflict").setup()', ['git-conflict']],
    'nombre en variable (no se ve)' => ['require(name)', []],
]);

it('ignora comentarios de Lua', function () {
    $source = <<<'LUA'
        -- require("comentado")
        local x = require("real") -- require("al-final")
        --[[ require("bloque")
        require("sigue-en-bloque") ]] local y = require("despues")
        --[==[ require("nivel") ]==]
        LUA;

    expect(modules($source))->toBe(['real', 'despues']);
});

it('en Vim ignora las líneas con " y ve el lua require', function () {
    $source = "\" lua require('comentado')\nlua require('activo').setup()\n";

    expect(modules($source, 'vim'))->toBe(['activo']);
});

it('marca como soft los require dentro de funciones y los de pcall', function () {
    $source = "local a = require('top')\nlocal function f()\n  return require('nested')\nend\nlocal ok = pcall(require, 'opt')\n";

    expect(array_map(static fn (array $r): array => [$r['module'], $r['line'], $r['soft']], LuaRequires::parse($source)))
        ->toBe([['top', 1, false], ['nested', 3, true], ['opt', 5, true]]);
});

it('devuelve las líneas de código numeradas, sin comentarios', function () {
    expect(LuaRequires::codeLines("local a = 1 -- uno\n-- nada\n\nlocal b = 2"))
        ->toBe([1 => 'local a = 1 ', 4 => 'local b = 2']);
});

it('deduce el lenguaje por la extensión', function () {
    expect(LuaRequires::language('plugin/general.vim'))->toBe('vim')
        ->and(LuaRequires::language('init.lua'))->toBe('lua');
});
