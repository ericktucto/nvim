<?php

declare(strict_types=1);

use Stix\Inspect\CommandFinder;
use Stix\Support\Filesystem;

it('encuentra comandos en la ayuda, en Lua y en Vimscript', function () {
    $dir = tree([
        'doc/x.txt' => "*:XOpen*  Abre algo\n*x-config*\n*:XClose*",
        'lua/x/init.lua' => "vim.api.nvim_create_user_command('XLua', function() end, {})\nlocal command = 'Nope'",
        'plugin/x.vim' => "command! -nargs=? -bang XVim call x#run()\ncom XShort echo 1\n\" command! XComentado",
        'tests/x_spec.lua' => "vim.api.nvim_create_user_command('XTest', f, {})",
    ]);

    try {
        expect(CommandFinder::find($dir))->toBe(['XClose', 'XLua', 'XOpen', 'XShort', 'XVim']);
    } finally {
        Filesystem::remove($dir);
    }
});

it('no encuentra nada en un plugin sin comandos', function () {
    $dir = tree(['lua/x.lua' => 'return {}']);

    try {
        expect(CommandFinder::find($dir))->toBe([]);
    } finally {
        Filesystem::remove($dir);
    }
});

it('lista archivos por extensión de forma recursiva', function () {
    $dir = tree(['a/b.lua' => '', 'a/c/d.LUA' => '', 'a/e.txt' => '']);

    try {
        expect(array_map(static fn (string $f): string => substr($f, strlen($dir) + 1), CommandFinder::files("{$dir}/a", ['lua'])))
            ->toBe(['a/b.lua', 'a/c/d.LUA'])
            ->and(CommandFinder::files("{$dir}/no-existe", ['lua']))->toBe([]);
    } finally {
        Filesystem::remove($dir);
    }
});
