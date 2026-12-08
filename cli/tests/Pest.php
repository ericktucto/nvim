<?php

declare(strict_types=1);

use Stix\Command\AddCommand;
use Stix\Plugin\SpecParser;
use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/*
|--------------------------------------------------------------------------
| Separación de pruebas
|--------------------------------------------------------------------------
|
| Unit:    una clase aislada; no toca git ni el repo de nvim.
| Feature: la app de punta a punta; git real (en un sandbox temporal),
|          el comando `add` o el binario `stix`.
|
| composer test:unit | composer test:feature | pest --group=unit
|
*/

pest()->group('unit')->in('Unit');
pest()->group('feature')->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Ejecuta `stix add` contra un sandbox. Por defecto acepta URLs file://
 * para usar los repos fixture locales en lugar de la red.
 *
 * @param array<string, mixed> $input
 */
function stixAdd(GitSandbox $sandbox, array $input, ?SpecParser $parser = null): CommandTester
{
    $tester = new CommandTester(new AddCommand($sandbox->root, $parser ?? new SpecParser(allowLocal: true)));
    $tester->execute(array_filter(
        $input + ['--category' => 'test', '--root' => $sandbox->root],
        static fn (mixed $value): bool => $value !== null,
    ));

    return $tester;
}

/**
 * Ejecuta un comando de stix contra el sandbox (agrega --root).
 *
 * @param array<string, mixed> $input
 */
function stixRun(Command $command, GitSandbox $sandbox, array $input = []): CommandTester
{
    $tester = new CommandTester($command);
    $tester->execute($input + ['--root' => $sandbox->root], ['decorated' => false]);

    return $tester;
}

/**
 * Archivos de un plugin fixture "de verdad": README, licencia, módulo Lua,
 * ayuda y un comando.
 *
 * @return array<string, string>
 */
function pluginFiles(string $module, string $command): array
{
    return [
        'README.md' => "# {$module}\n\n![badge](https://x/b.svg)\n\nA plugin used by the stix feature tests.\n",
        'LICENSE' => 'MIT License. Permission is hereby granted, free of charge, to any person',
        "lua/{$module}/init.lua" => "return { setup = function() end }\n",
        "doc/{$module}.txt" => "*{$module}.txt*\n*:{$command}*  hace algo\n",
    ];
}

/** Ruta al binario `stix` de la raíz del repo nvim. */
function stixBinary(): string
{
    return dirname(__DIR__, 2) . '/stix';
}

/**
 * Crea un árbol de archivos en un directorio temporal y devuelve su ruta.
 * Quien lo crea lo borra con Stix\Support\Filesystem::remove().
 *
 * @param array<string, string> $files ruta relativa => contenido
 */
function tree(array $files = []): string
{
    $dir = sys_get_temp_dir() . '/stix-tree-' . bin2hex(random_bytes(4));
    mkdir($dir, recursive: true);

    foreach ($files as $relative => $content) {
        $path = "{$dir}/{$relative}";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        file_put_contents($path, $content);
    }

    return $dir;
}
