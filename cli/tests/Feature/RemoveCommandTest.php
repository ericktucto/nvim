<?php

declare(strict_types=1);

use Stix\Command\RemoveCommand;
use Stix\Git\Repository;
use Stix\Inventory\Inventory;
use Stix\Support\Filesystem;
use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Ejecuta `stix remove` contra el sandbox.
 *
 * @param array<string, mixed> $input
 * @param null|list<string> $answers respuestas a la confirmación; null = sin terminal interactiva
 */
function stixRemove(GitSandbox $sandbox, array $input, ?array $answers = null): CommandTester
{
    $tester = new CommandTester(new RemoveCommand($sandbox->root));
    if ($answers !== null) {
        $tester->setInputs($answers);
    }
    $tester->execute($input + ['--root' => $sandbox->root], ['decorated' => false, 'interactive' => $answers !== null]);

    return $tester;
}

beforeEach(function () {
    $this->sandbox = GitSandbox::create([]);
    $this->sandbox->fixture('alpha', pluginFiles('alpha', 'AlphaRun'));
    $this->sandbox->fixture('beta', pluginFiles('beta', 'BetaRun'));
    $this->sandbox->install('core', 'alpha');
    $this->sandbox->install('ai', 'beta');
    $this->sandbox->git('commit', '-q', '-m', 'plugins');
    $this->repo = Repository::discover($this->sandbox->root);
});

afterEach(function () {
    $this->sandbox->destroy();
});

it('quita el submódulo sin dejar restos y deja el cambio listo para commit', function () {
    $tester = stixRemove($this->sandbox, ['plugins' => ['beta']], ['yes']);
    $display = $tester->getDisplay();
    $inventory = new Inventory($this->repo);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $display)
        ->and($display)
        ->toContain('¿Eliminar 1 plugin(s)?')
        ->toContain('submódulo quitado (y su gitdir en .git/modules)')
        ->toContain('1 plugin(s) eliminado(s)')
        ->and($this->repo->submodules())->toBe(['pack/core/start/alpha' => $this->sandbox->url('alpha')])
        ->and($this->sandbox->path('pack/ai'))->not->toBeDirectory()
        ->and($this->repo->modulesDir() . '/pack/ai')->not->toBeDirectory()
        ->and($this->sandbox->git('config', '--local', '--name-only', '--list'))->not->toContain('pack/ai/')
        ->and($this->sandbox->git('status', '--porcelain'))->toBe("M  .gitmodules\nD  pack/ai/start/beta\n")
        // lo que revisa doctor
        ->and($inventory->orphanModules())->toBe([])
        ->and($inventory->emptyCategories())->toBe([]);
});

it('acepta varios plugins, categoria/nombre y repetidos', function () {
    $tester = stixRemove($this->sandbox, ['plugins' => ['core/alpha', 'beta', 'alpha'], '--force' => true]);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
        ->and($tester->getDisplay())->toContain('Se eliminará(n) 2 plugin(s)')->toContain('2 plugin(s) eliminado(s)')
        ->and($this->repo->submodules())->toBe([])
        ->and($this->sandbox->path('pack'))->not->toBeDirectory();
});

it('no borra nada si algún plugin no existe', function () {
    $tester = stixRemove($this->sandbox, ['plugins' => ['beta', 'alpah'], '--force' => true]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('no hay ningún plugin "alpah"')->toContain('core/alpha')->toContain('No se borró nada')
        ->and($this->sandbox->path('pack/ai/start/beta'))->toBeDirectory();
});

it('pide confirmación y no borra nada si le dices que no', function () {
    $tester = stixRemove($this->sandbox, ['plugins' => ['beta']], ['no']);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Cancelado: no se borró nada.')
        ->and($this->sandbox->path('pack/ai/start/beta'))->toBeDirectory();
});

it('sin terminal interactiva exige --force', function () {
    $tester = stixRemove($this->sandbox, ['plugins' => ['beta']]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('usa --force')
        ->and($this->sandbox->path('pack/ai/start/beta'))->toBeDirectory();
});

it('avisa dónde lo usa tu config antes de borrar y lo recuerda al final', function () {
    $this->sandbox->writeConfig([
        'init.lua' => "require('beta').setup()\nrequire('alpha')\n",
        'lua/viejo.lua' => "require('beta')\n",
    ]);

    $tester = stixRemove($this->sandbox, ['plugins' => ['beta']], ['yes']);
    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $display)
        ->and($display)
        ->toContain('tu config lo usa; esto deja de funcionar:')
        ->toContain('Referencias que quedan en tu config')
        ->toContain('✗ init.lua:1  require("beta")')
        ->toContain('i lua/viejo.lua:1  require("beta")  (no se carga)')
        ->not->toContain('require("alpha")')
        ->and(strpos($display, 'deja de funcionar'))->toBeLessThan(strpos($display, '¿Eliminar'));
});

it('no borra cambios locales sin --force', function () {
    file_put_contents($this->sandbox->path('pack/ai/start/beta/README.md'), 'cambio local');

    $blocked = stixRemove($this->sandbox, ['plugins' => ['beta']], ['yes']);

    expect($blocked->getStatusCode())->toBe(Command::FAILURE)
        ->and($blocked->getDisplay())->toContain('1 archivo(s) con cambios sin commitear')->toContain('usa --force')
        ->and($this->sandbox->path('pack/ai/start/beta/README.md'))->toBeFile();

    $forced = stixRemove($this->sandbox, ['plugins' => ['beta'], '--force' => true]);

    expect($forced->getStatusCode())->toBe(Command::SUCCESS, $forced->getDisplay())
        ->and($this->sandbox->path('pack/ai/start/beta'))->not->toBeDirectory();
});

it('borra un clon sin registrar', function () {
    $this->sandbox->fixture('gamma');
    $this->sandbox->install('personal', 'gamma', registered: false);

    $tester = stixRemove($this->sandbox, ['plugins' => ['gamma']], ['yes']);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
        ->and($tester->getDisplay())->toContain('(clon sin registrar)')->toContain('clon borrado')
        ->and($this->sandbox->path('pack/personal'))->not->toBeDirectory()
        ->and($this->sandbox->git('status', '--porcelain'))->toBe('');
});

it('no borra un clon sin remoto sin --force', function () {
    $this->sandbox->fixture('gamma');
    $path = $this->sandbox->install('personal', 'gamma', registered: false);
    $this->sandbox->gitIn($this->sandbox->path($path), 'remote', 'remove', 'origin');

    $tester = stixRemove($this->sandbox, ['plugins' => ['gamma']], ['yes']);

    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('es un clon sin remoto')
        ->and($this->sandbox->path($path))->toBeDirectory();
});

it('limpia un submódulo registrado cuya carpeta ya no existe', function () {
    Filesystem::remove($this->sandbox->path('pack/ai/start/beta'));

    $tester = stixRemove($this->sandbox, ['plugins' => ['ai/beta'], '--force' => true]);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
        ->and($this->repo->submodules())->not->toHaveKey('pack/ai/start/beta')
        ->and($this->repo->modulesDir() . '/pack/ai')->not->toBeDirectory()
        ->and($this->sandbox->git('status', '--porcelain'))->toBe("M  .gitmodules\nD  pack/ai/start/beta\n");
});

it('autocompleta los nombres de los plugins', function () {
    $tester = new CommandCompletionTester(new RemoveCommand($this->sandbox->root));

    expect($tester->complete(['']))->toBe(['beta', 'ai/beta', 'alpha', 'core/alpha']);
});
