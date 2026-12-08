<?php

declare(strict_types=1);

use Stix\Ai\Explainer;
use Stix\Command\ShowCommand;
use Stix\Tests\Support\FakeExplainer;
use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    $this->sandbox = GitSandbox::create([]);
    $this->sandbox->fixture('alpha.nvim', pluginFiles('alpha', 'AlphaRun'));
    $this->sandbox->install('core', 'alpha.nvim');
    $this->sandbox->writeConfig([
        'init.lua' => "require('config')\n",
        'lua/config/init.lua' => "require('alpha').setup()\nvim.keymap.set('n', '<leader>a', '<cmd>AlphaRun<cr>')\n",
        'lua/old.lua' => "require('alpha')\n",
    ]);
});

afterEach(function () {
    $this->sandbox->destroy();
});

/**
 * @param array<string, mixed> $input
 * @param (\Closure(bool): Explainer)|null $factory
 */
function show(GitSandbox $sandbox, array $input, ?\Closure $factory = null): CommandTester
{
    return stixRun(new ShowCommand($sandbox->root, $factory), $sandbox, $input);
}

it('muestra el detalle del plugin y dónde lo usas', function () {
    $tester = show($this->sandbox, ['plugin' => 'alpha.nvim']);
    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $display)
        ->and($display)
        ->toContain('alpha.nvim  core/alpha.nvim')
        ->toContain('A plugin used by the stix feature tests.')
        ->toContain($this->sandbox->url('alpha.nvim'))
        ->toContain('pack/core/start/alpha.nvim  (se carga al iniciar)')
        ->toContain('ok (submódulo)')
        ->toContain('MIT')
        ->toContain('require("alpha")')
        ->toContain(':AlphaRun')
        ->toContain(':help alpha')
        ->toContain('lo usas en tu config')
        ->toContain('lua/config/init.lua:1  require("alpha")')
        ->toContain('lua/config/init.lua:2  :AlphaRun')
        ->toMatch('/lua\/old\.lua:1\s+require\("alpha"\)\s+\(no se carga\)/');
});

it('acepta categoría/nombre', function () {
    expect(show($this->sandbox, ['plugin' => 'core/alpha.nvim'])->getStatusCode())->toBe(Command::SUCCESS);
});

it('sugiere el nombre más parecido si no existe', function () {
    $tester = show($this->sandbox, ['plugin' => 'alpa.nvim']);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('no hay ningún plugin "alpa.nvim"')->toContain('core/alpha.nvim');
});

it('pide categoría/nombre si el nombre es ambiguo', function () {
    $this->sandbox->install('extra', 'alpha.nvim', registered: false);

    $tester = show($this->sandbox, ['plugin' => 'alpha.nvim']);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('ambiguo')->toContain('core/alpha.nvim')->toContain('extra/alpha.nvim');
});

it('--ai agrega la explicación con el README y tu config', function () {
    $explainer = new FakeExplainer(['## Qué hace', "\nExplica cosas."]);
    $refresh = null;

    $tester = show($this->sandbox, ['plugin' => 'alpha.nvim', '--ai' => true, '--refresh' => true], function (bool $r) use ($explainer, &$refresh): Explainer {
        $refresh = $r;

        return $explainer;
    });

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
        ->and($tester->getDisplay())->toContain('Explicación (fake-model)')->toContain("## Qué hace\nExplica cosas.")
        ->and($refresh)->toBeTrue()
        ->and($explainer->calls)->toBe(1)
        ->and($explainer->lastRequest?->readme)->toContain('A plugin used by the stix feature tests.')
        ->and($explainer->lastRequest?->configFiles)->toBe([
            'lua/config/init.lua' => ['content' => "require('alpha').setup()\nvim.keymap.set('n', '<leader>a', '<cmd>AlphaRun<cr>')\n", 'active' => true],
            'lua/old.lua' => ['content' => "require('alpha')\n", 'active' => false],
        ]);
});

it('--ai informa el error de la API sin perder el detalle', function () {
    $tester = show($this->sandbox, ['plugin' => 'alpha.nvim', '--ai' => true], fn (bool $r): Explainer => new FakeExplainer(['parcial'], fail: true));

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('A plugin used by the stix feature tests.')->toContain('parcial')->toContain('se cortó');
});

it('--ai falla si no hay un explainer configurado', function () {
    $tester = show($this->sandbox, ['plugin' => 'alpha.nvim', '--ai' => true]);

    expect($tester->getStatusCode())->toBe(Command::INVALID)
        ->and($tester->getDisplay())->toContain('--ai no está disponible');
});

it('autocompleta los nombres de plugin', function () {
    $tester = new CommandCompletionTester(new ShowCommand($this->sandbox->root));

    expect($tester->complete(['']))->toBe(['alpha.nvim', 'core/alpha.nvim']);
});
