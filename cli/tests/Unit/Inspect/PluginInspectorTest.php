<?php

declare(strict_types=1);

use Stix\Inspect\PluginInspector;
use Stix\Support\Filesystem;

it('reúne los metadatos de un plugin', function () {
    $dir = tree([
        'README.md' => "# x.nvim\n\nDoes x things for Neovim.",
        'LICENSE' => 'Permission is hereby granted, free of charge, to any person',
        'lua/x/init.lua' => "vim.api.nvim_create_user_command('XRun', f, {})",
        'lua/x_helpers.lua' => '',
        'lua/empty/readme.txt' => 'sin lua',
        'doc/x.txt' => '*:XHelp*',
        'colors/x-dark.lua' => '',
        'plugin/x.lua' => '',
        'after/ftplugin/lua.lua' => '',
    ]);

    try {
        $details = PluginInspector::inspect($dir);

        expect($details->description)->toBe('Does x things for Neovim.')
            ->and($details->readme)->toBe("{$dir}/README.md")
            ->and($details->license)->toBe('MIT')
            ->and($details->modules)->toBe(['x', 'x_helpers'])
            ->and($details->commands)->toBe(['XHelp', 'XRun'])
            ->and($details->helpFiles)->toBe(['x'])
            ->and($details->colorschemes)->toBe(['x-dark'])
            ->and($details->runtimeDirs)->toBe(['plugin', 'after'])
            ->and($details->looksLikePlugin())->toBeTrue();
    } finally {
        Filesystem::remove($dir);
    }
});

it('usa el nombre del archivo si no reconoce la licencia', function () {
    $dir = tree(['COPYING' => 'Licencia propia']);

    try {
        expect(PluginInspector::inspect($dir)->license)->toBe('COPYING');
    } finally {
        Filesystem::remove($dir);
    }
});

it('un repo sin lua/, colors/ ni runtime no parece un plugin', function () {
    $dir = tree(['package.json' => '{}', 'src/server.ts' => '']);

    try {
        $details = PluginInspector::inspect($dir);
        expect($details->looksLikePlugin())->toBeFalse()
            ->and($details->description)->toBeNull()
            ->and($details->license)->toBeNull();
    } finally {
        Filesystem::remove($dir);
    }
});

it('una carpeta que no existe da metadatos vacíos', function () {
    expect(PluginInspector::inspect('/no/existe')->modules)->toBe([]);
});
