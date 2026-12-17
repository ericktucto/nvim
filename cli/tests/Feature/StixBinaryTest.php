<?php

declare(strict_types=1);

use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Process\Process;

/**
 * Ejecuta `php stix …` como lo harías tú (igual que `php artisan`).
 *
 * @param list<string> $args
 * @param array<string, string|false> $env
 */
function runStix(array $args, ?string $cwd = null, array $env = []): Process
{
    $process = new Process([PHP_BINARY, stixBinary(), ...$args], $cwd ?? dirname(stixBinary()), $env + GitSandbox::ENV);
    $process->run();

    return $process;
}

it('existe en la raíz del repo nvim y es ejecutable', function () {
    expect(stixBinary())->toBeFile()
        ->and(is_executable(stixBinary()))->toBeTrue();
});

it('php stix list muestra todos los comandos', function () {
    $process = runStix(['list']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('stix 0.1.0')
        ->toContain('add')->toContain('remove')->toContain('plugins')->toContain('show')->toContain('doctor');
});

it('php stix plugins/show/doctor funcionan de punta a punta sin credenciales de la API', function () {
    $sandbox = GitSandbox::create([]);
    $sandbox->fixture('alpha', pluginFiles('alpha', 'AlphaRun'));
    $sandbox->install('core', 'alpha');
    $sandbox->writeConfig(['init.lua' => "require('alpha')\n"]);
    $env = ['ANTHROPIC_API_KEY' => false];

    try {
        $plugins = runStix(['plugins', '--json', "--root={$sandbox->root}"], env: $env);
        $show = runStix(['show', 'alpha', "--root={$sandbox->root}"], env: $env);
        $doctor = runStix(['doctor', "--root={$sandbox->root}"], env: $env);

        expect($plugins->getExitCode())->toBe(0, $plugins->getErrorOutput())
            ->and(json_decode($plugins->getOutput(), true)[0]['id'] ?? null)->toBe('core/alpha')
            ->and($show->getExitCode())->toBe(0, $show->getErrorOutput())
            ->and($show->getOutput())->toContain('lo usas en tu config')
            ->and($doctor->getExitCode())->toBe(0, $doctor->getOutput())
            ->and($doctor->getOutput())->toContain('Todo en orden');
    } finally {
        $sandbox->destroy();
    }
});

it('php stix add --help documenta las opciones', function () {
    $process = runStix(['add', '--help']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('--category')->toContain('--jobs')->toContain('--name');
});

it('funciona aunque se llame desde otro directorio', function () {
    $process = runStix(['list'], sys_get_temp_dir());

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('add');
});

it('php stix add sin argumentos falla', function () {
    expect(runStix(['add'])->getExitCode())->not->toBe(0);
});

it('php stix add reporta repos inválidos de punta a punta', function () {
    $sandbox = GitSandbox::create([]);

    try {
        $process = runStix(['add', 'no-es-un-repo', '-c', 'test', "--root={$sandbox->root}"]);

        expect($process->getExitCode())->toBe(1)
            ->and($process->getOutput())->toContain('repo inválido')
            ->and($sandbox->path('pack'))->not->toBeDirectory();
    } finally {
        $sandbox->destroy();
    }
});

it('php stix completion bash genera el autocompletado', function () {
    $process = runStix(['completion', 'bash']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('complete -F');
});
