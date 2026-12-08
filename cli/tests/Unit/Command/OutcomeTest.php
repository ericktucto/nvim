<?php

declare(strict_types=1);

use Stix\Command\Outcome;

it('empieza pendiente', function () {
    $outcome = new Outcome('core/flash.nvim', 'pack/core/start/flash.nvim');

    expect($outcome)
        ->ok->toBeNull()
        ->message->toBe('')
        ->label->toBe('core/flash.nvim')
        ->path->toBe('pack/core/start/flash.nvim');
});

it('la ruta es opcional (repos que ni siquiera se pudieron interpretar)', function () {
    expect((new Outcome('foo'))->path)->toBe('');
});

it('marca éxito', function () {
    $outcome = new Outcome('core/x');
    $outcome->succeed('https://github.com/a/x.git');

    expect($outcome)->ok->toBeTrue()->message->toBe('https://github.com/a/x.git');
});

it('marca falla, y una falla posterior reemplaza el mensaje', function () {
    $outcome = new Outcome('core/x');
    $outcome->succeed('ok');
    $outcome->fail('git clone falló');

    expect($outcome)->ok->toBeFalse()->message->toBe('git clone falló');
});
