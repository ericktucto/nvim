<?php

declare(strict_types=1);

use Stix\Inspect\ModuleIndex;
use Stix\Support\Filesystem;

beforeEach(function () {
    $this->root = tree([
        'lua/config/init.lua' => '',
        'lua/config/ui.lua' => '',
        'pack/a/start/lualine/lua/lualine.lua' => '',
        'pack/a/start/lualine/lua/lualine/utils.lua' => '',
        'pack/a/start/catppuccin/lua/lualine/themes/catppuccin.lua' => '',
        'pack/a/start/catppuccin/lua/catppuccin/init.lua' => '',
    ]);
    $dirs = [
        'a/lualine' => "{$this->root}/pack/a/start/lualine",
        'a/catppuccin' => "{$this->root}/pack/a/start/catppuccin",
    ];
    $this->index = new ModuleIndex($this->root, $dirs, ['a/lualine' => ['lualine'], 'a/catppuccin' => ['catppuccin', 'lualine']]);
});

afterEach(function () {
    Filesystem::remove($this->root);
});

it('resuelve módulos de tu config (archivo o init.lua)', function () {
    expect($this->index->configFile('config'))->toBe('lua/config/init.lua')
        ->and($this->index->configFile('config.ui'))->toBe('lua/config/ui.lua')
        ->and($this->index->configFile('config.nope'))->toBeNull();
});

it('con una raíz compartida, elige al plugin que tiene el archivo exacto', function () {
    expect($this->index->owners('lualine'))->toBe(['a/lualine'])
        ->and($this->index->owners('lualine.utils'))->toBe(['a/lualine'])
        ->and($this->index->owners('lualine.themes.catppuccin'))->toBe(['a/catppuccin'])
        ->and($this->index->owners('catppuccin'))->toBe(['a/catppuccin']);
});

it('si nadie tiene el archivo, devuelve a todos los que comparten la raíz', function () {
    expect($this->index->owners('lualine.generado'))->toBe(['a/lualine', 'a/catppuccin'])
        ->and($this->index->owners('desconocido'))->toBe([]);
});

it('reconoce los módulos internos de Lua y Neovim', function (string $module, bool $builtin) {
    expect(ModuleIndex::isBuiltin($module))->toBe($builtin);
})->with([
    ['vim', true], ['vim.lsp.util', true], ['jit.profile', true], ['ffi', true], ['string.buffer', true],
    ['gitsigns', false], ['vimwiki', false],
]);
