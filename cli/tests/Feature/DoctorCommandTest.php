<?php

declare(strict_types=1);

use Stix\Command\DoctorCommand;
use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Console\Command\Command;

beforeEach(function () {
    $this->sandbox = GitSandbox::create([]);
    $this->sandbox->fixture('alpha', pluginFiles('alpha', 'AlphaRun'));
    $this->sandbox->fixture('beta', pluginFiles('beta', 'BetaRun'));
    $this->sandbox->install('core', 'alpha');
    $this->sandbox->writeConfig(['init.lua' => "require('alpha').setup()\n"]);
});

afterEach(function () {
    $this->sandbox->destroy();
});

it('sale bien si todo está en orden', function () {
    $tester = stixRun(new DoctorCommand($this->sandbox->root), $this->sandbox);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
        ->and($tester->getDisplay())->toContain('1 plugin(s) revisados: 0 error(es), 0 aviso(s), 0 nota(s). Todo en orden.');
});

it('agrupa los hallazgos por gravedad, con sugerencias, y sale con error', function () {
    $this->sandbox->install('extra', 'beta', registered: false);
    $this->sandbox->writeConfig([
        'init.lua' => "require('alpha').setup()\nrequire('falta')\n",
        'lua/viejo.lua' => "require('tampoco')\n",
    ]);

    $tester = stixRun(new DoctorCommand($this->sandbox->root), $this->sandbox);
    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::FAILURE, $display)
        ->and($display)
        ->toContain('Errores (2)')
        ->toContain('✗ extra/beta: es un clon sin registrar en .gitmodules')
        ->toContain('→ git submodule add ' . $this->sandbox->url('beta') . ' pack/extra/start/beta')
        ->toContain('✗ init.lua:2: require("falta")')
        ->toContain('Avisos (1)')
        ->toContain('! extra/beta: no se encontró ningún uso')
        ->toContain(':BetaRun')
        ->toContain('Información (1)')
        ->toContain('i lua/viejo.lua:1: require("tampoco")')
        ->toContain('2 plugin(s) revisados: 2 error(es), 1 aviso(s), 1 nota(s).')
        ->and(strpos($display, 'Errores'))->toBeLessThan(strpos($display, 'Avisos'))
        ->and(strpos($display, 'Avisos'))->toBeLessThan(strpos($display, 'Información'));
});

it('solo con avisos no sale con error', function () {
    file_put_contents($this->sandbox->path('pack/core/start/alpha/README.md'), 'cambio local');

    $tester = stixRun(new DoctorCommand($this->sandbox->root), $this->sandbox);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
        ->and($tester->getDisplay())->toContain('! core/alpha:')->toContain('1 archivo(s)');
});
