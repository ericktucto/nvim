<?php

declare(strict_types=1);

use Stix\Command\PluginsCommand;
use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Console\Command\Command;

beforeEach(function () {
    $this->sandbox = GitSandbox::create([]);
    $this->sandbox->fixture('alpha', pluginFiles('alpha', 'AlphaRun'));
    $this->sandbox->fixture('beta', pluginFiles('beta', 'BetaRun'));
    $this->sandbox->fixture('gamma');
});

afterEach(function () {
    $this->sandbox->destroy();
});

function plugins(GitSandbox $sandbox, array $input = []): Symfony\Component\Console\Tester\CommandTester
{
    return stixRun(new PluginsCommand($sandbox->root), $sandbox, $input);
}

it('lista los plugins por categoría con versión, estado y descripción', function () {
    $this->sandbox->install('core', 'alpha');
    $this->sandbox->install('ui', 'beta');
    $this->sandbox->install('ui', 'gamma', registered: false);

    $tester = plugins($this->sandbox);
    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $display)
        ->and($display)->toContain('core (1)')->toContain('ui (2)')
        ->and($display)->toMatch('/alpha\s+[0-9a-f]{7}\s+\d{4}-\d{2}-\d{2}\s+ok\s+A plugin used by the stix/')
        ->and($display)->toMatch('/gamma\s+[0-9a-f]{7}\s+\S+\s+sin registrar\s+sin descripción/')
        ->and($display)->toContain('3 plugin(s): 2 submódulo(s), 1 sin registrar.');
});

it('filtra por categoría', function () {
    $this->sandbox->install('core', 'alpha');
    $this->sandbox->install('ui', 'beta');

    $display = plugins($this->sandbox, ['--category' => 'ui'])->getDisplay();

    expect($display)->toContain('beta')->not->toContain('alpha');
});

it('rechaza una categoría que no existe', function () {
    $this->sandbox->install('core', 'alpha');

    $tester = plugins($this->sandbox, ['--category' => 'nada']);

    expect($tester->getStatusCode())->toBe(Command::INVALID)
        ->and($tester->getDisplay())->toContain('No hay plugins en la categoría "nada"')->toContain('core');
});

it('avisa si no hay plugins', function () {
    expect(plugins($this->sandbox)->getDisplay())->toContain('No hay plugins en pack/.');
});

it('da JSON para scripts', function () {
    $this->sandbox->install('core', 'alpha');

    $tester = plugins($this->sandbox, ['--json' => true]);
    $data = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS)
        ->and($data)->toHaveCount(1)
        ->and($data[0])->toMatchArray([
            'id' => 'core/alpha',
            'path' => 'pack/core/start/alpha',
            'loading' => 'start',
            'url' => $this->sandbox->url('alpha'),
            'status' => 'ok',
            'description' => 'A plugin used by the stix feature tests.',
        ])
        ->and($data[0])->not->toHaveKey('updates');
});

it('--outdated trae el remoto y cuenta commits y tags nuevos sin tocar el plugin', function () {
    $path = $this->sandbox->install('core', 'alpha');
    $this->sandbox->install('core', 'beta');
    $head = trim($this->sandbox->gitIn($this->sandbox->path($path), 'rev-parse', 'HEAD'));

    $this->sandbox->commitFixture('alpha', ['NEWS.md' => 'uno']);
    $this->sandbox->commitFixture('alpha', ['NEWS.md' => 'dos'], tag: 'v2.0.0');

    $tester = plugins($this->sandbox, ['--outdated' => true, '--jobs' => '2']);
    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::SUCCESS, $display)
        ->and($display)->toContain('Buscando actualizaciones de 2 plugin(s) con 2 job(s)')
        ->and($display)->toMatch('/alpha\s.*2 commit\(s\), nuevo tag v2\.0\.0/')
        ->and($display)->toMatch('/beta\s.*al día/')
        ->and($display)->toContain('1 con actualizaciones.')
        // el working tree del plugin queda igual
        ->and(trim($this->sandbox->gitIn($this->sandbox->path($path), 'rev-parse', 'HEAD')))->toBe($head);

    $json = json_decode(plugins($this->sandbox, ['--outdated' => true, '--json' => true])->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    expect($json[0]['updates'])->toBe(['behind' => 2, 'latest_tag' => 'v2.0.0', 'error' => null]);
});

it('--outdated sigue con los demás si un remoto falla, y sale con error', function () {
    $this->sandbox->install('core', 'alpha');
    $broken = $this->sandbox->install('core', 'beta', registered: false);
    $this->sandbox->gitIn($this->sandbox->path($broken), 'remote', 'set-url', 'origin', 'file:///no/existe');

    $tester = plugins($this->sandbox, ['--outdated' => true]);
    $display = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(Command::FAILURE, $display)
        ->and($display)->toMatch('/alpha\s.*al día/')
        ->and($display)->toMatch('/beta\s.*error:/')
        ->and($display)->toContain('1 con error');
});
