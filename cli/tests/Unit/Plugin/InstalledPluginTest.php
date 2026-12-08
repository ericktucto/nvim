<?php

declare(strict_types=1);

use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;

function installed(array $overrides = []): InstalledPlugin
{
    return new InstalledPlugin(...$overrides + ['category' => 'core', 'name' => 'gitsigns', 'status' => PluginStatus::Ok]);
}

it('arma la ruta y el id', function () {
    expect(installed()->path())->toBe('pack/core/start/gitsigns')
        ->and(installed()->id())->toBe('core/gitsigns')
        ->and(installed(['loading' => 'opt'])->path())->toBe('pack/core/opt/gitsigns');
});

it('muestra la versión a partir de git describe', function (?string $describe, ?string $head, ?string $expected) {
    expect(installed(['describe' => $describe, 'head' => $head])->version())->toBe($expected);
})->with([
    'justo en un tag' => ['v1.10.2', 'abcdef1234', 'v1.10.2'],
    'commits después del tag' => ['v2.13.1-3-g9a88eae', 'abcdef1234', 'v2.13.1+3'],
    'tag con guiones' => ['compat-nvim-0.5-77-g86fe395', 'abcdef1234', 'compat-nvim-0.5+77'],
    'sin tags: commit corto' => [null, '584130d0123456', '584130d'],
    'sin datos' => [null, null, null],
]);

it('acorta la URL a owner/repo para GitHub y GitLab', function (?string $url, ?string $expected) {
    expect(installed(['url' => $url])->slug())->toBe($expected);
})->with([
    'github con .git' => ['https://github.com/lewis6991/gitsigns.nvim.git', 'lewis6991/gitsigns.nvim'],
    'github sin .git' => ['https://github.com/folke/snacks.nvim', 'folke/snacks.nvim'],
    'gitlab' => ['https://gitlab.com/gabmus/vim-blueprint', 'gabmus/vim-blueprint'],
    'ssh' => ['git@github.com:user/repo.git', 'user/repo'],
    'otra URL' => ['file:///tmp/x', 'file:///tmp/x'],
    'sin URL' => [null, null],
]);
