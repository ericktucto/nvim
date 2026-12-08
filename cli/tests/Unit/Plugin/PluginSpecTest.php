<?php

declare(strict_types=1);

use Stix\Plugin\PluginSpec;

it('arma la ruta dentro de pack/<categoria>/start', function () {
    $spec = new PluginSpec('https://github.com/folke/flash.nvim.git', 'core', 'flash.nvim');

    expect($spec->path())->toBe('pack/core/start/flash.nvim')
        ->and($spec->id())->toBe('core/flash.nvim');
});

it('es inmutable', function () {
    $spec = new PluginSpec('https://github.com/a/b.git', 'core', 'b');

    $spec->name = 'otro';
})->throws(Error::class, 'readonly');
