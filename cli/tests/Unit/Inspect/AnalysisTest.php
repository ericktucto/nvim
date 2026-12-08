<?php

declare(strict_types=1);

use Stix\Inspect\Analysis;
use Stix\Inspect\Reference;
use Stix\Inspect\UsageKind;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Stix\Support\Filesystem;

/*
 * Una config de nvim de ejemplo, con plugins que cubren cada tipo de uso.
 */
beforeEach(function () {
    $plugins = [
        'gitsigns' => ['lua/gitsigns/init.lua' => "local util = require('plen.util')\nreturn {}"],
        'plen' => ['lua/plen/util.lua' => 'return {}'],
        'tree' => [
            'lua/tree/init.lua' => "local ok, icons = pcall(require, 'icons')\nreturn {}",
            'plugin/tree.lua' => "vim.api.nvim_create_user_command('TreeToggle', function() end, {})",
        ],
        'icons' => ['lua/icons.lua' => 'return {}'],
        'deadplug' => ['lua/deadplug.lua' => 'return {}'],
        'lsppart' => ['lua/lsppart.lua' => 'return {}'],
        'offpart' => ['lua/offpart.lua' => 'return {}'],
        'theme' => ['colors/darkish.vim' => 'hi clear'],
        'othertheme' => ['colors/bright.lua' => 'vim.cmd("hi clear")'],
        'vimonly' => ['plugin/vimonly.vim' => 'let g:x = 1'],
        'server' => ['package.json' => '{}', 'README.md' => "# server\n\nA language server written in TypeScript."],
        'unused' => ['lua/unused.lua' => 'return {}'],
        'shared' => ['lua/tree/themes/shared.lua' => 'return {}'],
    ];

    $files = [
        'init.lua' => 'require("config")',
        'lua/config/init.lua' => "require('config.ui')\nlocal gs = require('gitsigns')\nvim.lsp.enable({ 'lua_ls' })",
        'lua/config/ui.lua' => "vim.keymap.set('n', '<leader>e', '<cmd>TreeToggle<CR>')\nvim.cmd.colorscheme('darkish')\nlocal tbl = obj:TreeToggle()",
        'lua/config/dead.lua' => "require('deadplug')\nrequire('not_installed_dead')",
        'after/plugin/extra.lua' => "local x = require('missing_top')\nlocal function f()\n  return require('missing_soft')\nend\nlocal v = require('vim.lsp')\nlocal own = require('config.nope')",
        'lsp/lua_ls.lua' => "return { settings = require('lsppart') }",
        'lsp/off.lua' => "return require('offpart')",
    ];
    foreach ($plugins as $name => $pluginFiles) {
        foreach ($pluginFiles as $relative => $content) {
            $files["pack/core/start/{$name}/{$relative}"] = $content;
        }
    }

    $this->root = tree($files);
    $this->analysis = Analysis::run($this->root, array_map(
        static fn (string $name): InstalledPlugin => new InstalledPlugin('core', $name, PluginStatus::Ok),
        array_keys($plugins),
    ));
});

afterEach(function () {
    Filesystem::remove($this->root);
});

it('sabe qué archivos carga Neovim', function () {
    expect($this->analysis->report->files)->toBe([
        'init.lua' => true,
        'after/plugin/extra.lua' => true,
        'lsp/lua_ls.lua' => true,  // activado con vim.lsp.enable
        'lsp/off.lua' => false,    // nadie lo activa
        'lua/config/dead.lua' => false,
        'lua/config/init.lua' => true,
        'lua/config/ui.lua' => true,
    ]);
});

it('encuentra los require de módulos que nadie define', function () {
    $missing = array_map(
        static fn (Reference $r): array => [$r->name, $r->location(), $r->active, $r->soft, $r->ownNamespace],
        $this->analysis->report->missing,
    );

    expect($missing)->toBe([
        ['missing_top', 'after/plugin/extra.lua:1', true, false, false],
        ['missing_soft', 'after/plugin/extra.lua:3', true, true, false],
        ['config.nope', 'after/plugin/extra.lua:6', true, false, true],
        ['not_installed_dead', 'lua/config/dead.lua:2', false, false, false],
    ]);
});

it('ve require, comandos y colorscheme que apuntan a plugins', function () {
    $refs = array_map(
        static fn (Reference $r): string => implode(' ', [$r->describe(), implode(',', $r->plugins), $r->active ? 'activo' : 'inactivo']),
        $this->analysis->report->references,
    );

    expect($refs)->toContain('require("gitsigns") core/gitsigns activo')
        ->toContain(':TreeToggle core/tree activo')
        ->toContain('colorscheme darkish core/theme activo')
        ->toContain('require("lsppart") core/lsppart activo')
        ->toContain('require("offpart") core/offpart inactivo')
        ->toContain('require("deadplug") core/deadplug inactivo')
        ->and(count(array_filter($refs, static fn (string $r): bool => str_starts_with($r, ':TreeToggle'))))->toBe(1); // obj:TreeToggle() no cuenta
});

it('clasifica el uso de cada plugin', function (string $plugin, UsageKind $kind) {
    expect($this->analysis->usages["core/{$plugin}"]->kind)->toBe($kind);
})->with([
    ['gitsigns', UsageKind::Config],
    ['tree', UsageKind::Config],        // por el comando
    ['theme', UsageKind::Config],       // por el colorscheme
    ['lsppart', UsageKind::Config],     // desde un lsp/ activado
    ['plen', UsageKind::Dependency],    // gitsigns lo requiere al cargarse
    ['icons', UsageKind::Optional],     // tree lo usa con pcall
    ['deadplug', UsageKind::Inactive],
    ['offpart', UsageKind::Inactive],   // solo en un lsp/ que no se activa
    ['othertheme', UsageKind::Theme],
    ['vimonly', UsageKind::Runtime],
    ['server', UsageKind::NotAPlugin],
    ['unused', UsageKind::None],
    ['shared', UsageKind::None],        // comparte la raíz "tree" pero nadie usa sus archivos
]);

it('dice quién depende de cada plugin', function () {
    expect($this->analysis->usages['core/plen']->dependents)->toBe(['core/gitsigns'])
        ->and($this->analysis->usages['core/icons']->optionalDependents)->toBe(['core/tree']);
});
