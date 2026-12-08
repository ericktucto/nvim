<?php

declare(strict_types=1);

use Stix\Doctor\Doctor;
use Stix\Doctor\Finding;
use Stix\Doctor\Level;
use Stix\Inspect\ConfigReport;
use Stix\Inspect\PluginDetails;
use Stix\Inspect\Reference;
use Stix\Inspect\Usage;
use Stix\Inspect\UsageKind;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;

function plugin(string $name, PluginStatus $status = PluginStatus::Ok, array $extra = []): InstalledPlugin
{
    return new InstalledPlugin(...$extra + ['category' => 'core', 'name' => $name, 'status' => $status]);
}

function missingRef(string $module, string $file, int $line, bool $active, bool $soft = false, bool $own = false): Reference
{
    return new Reference($file, $line, Reference::REQUIRE, $module, [], $active, $soft, $own);
}

/**
 * @param list<Finding> $findings
 * @return list<string>
 */
function summarize(array $findings): array
{
    return array_map(static fn (Finding $f): string => "{$f->level->name} {$f->subject}", $findings);
}

it('no reporta nada si todo está en orden', function () {
    $findings = Doctor::diagnose(
        [plugin('a')],
        ['core/a' => new PluginDetails(modules: ['a'])],
        ['core/a' => new Usage(UsageKind::Config)],
        new ConfigReport([], [], []),
    );

    expect($findings)->toBe([]);
});

it('reporta los problemas de git de cada plugin', function () {
    $plugins = [
        plugin('suelto', PluginStatus::Unregistered, ['url' => 'https://github.com/x/suelto']),
        plugin('sin-carpeta', PluginStatus::Missing),
        plugin('vacio', PluginStatus::Uninitialized),
        plugin('movido', PluginStatus::Modified, ['head' => 'aaaaaaa1', 'registeredSha' => 'bbbbbbb2']),
    ];

    $findings = Doctor::diagnose($plugins, [], [], new ConfigReport([], [], []));

    expect(summarize($findings))->toBe([
        'Error core/sin-carpeta',
        'Error core/suelto',
        'Error core/vacio',
        'Warning core/movido',
    ])
        ->and($findings[1]->hint)->toBe('git submodule add https://github.com/x/suelto pack/core/start/suelto && git submodule absorbgitdirs pack/core/start/suelto')
        ->and($findings[0]->hint)->toBe('git submodule update --init pack/core/start/sin-carpeta')
        ->and($findings[3]->message)->toContain('aaaaaaa')->toContain('bbbbbbb');
});

it('reporta cómo se usa (o no) cada plugin', function () {
    $plugins = [plugin('nada'), plugin('muerto'), plugin('server'), plugin('icons'), plugin('tema'), plugin('dep'), plugin('vim')];
    $usages = [
        'core/nada' => new Usage(UsageKind::None),
        'core/muerto' => new Usage(UsageKind::Inactive, [new Reference('lua/x.lua', 1, Reference::REQUIRE, 'muerto', ['core/muerto'], false)]),
        'core/server' => new Usage(UsageKind::NotAPlugin),
        'core/icons' => new Usage(UsageKind::Optional, optionalDependents: ['core/tree']),
        'core/tema' => new Usage(UsageKind::Theme),
        'core/dep' => new Usage(UsageKind::Dependency, dependents: ['core/a']),
        'core/vim' => new Usage(UsageKind::Runtime),
    ];
    $details = ['core/nada' => new PluginDetails(commands: ['NadaRun']), 'core/tema' => new PluginDetails(colorschemes: ['oscuro'])];

    $findings = Doctor::diagnose($plugins, $details, $usages, new ConfigReport([], [], []));

    expect(summarize($findings))->toBe([
        'Warning core/muerto',
        'Warning core/nada',
        'Warning core/server',
        'Info core/icons',
        'Info core/tema',
    ])
        ->and($findings[0]->message)->toContain('lua/x.lua')
        ->and($findings[1]->hint)->toContain(':NadaRun')
        ->and($findings[3]->message)->toContain('core/tree')
        ->and($findings[4]->message)->toContain('oscuro');
});

it('no analiza el uso de plugins sin código en disco', function () {
    $findings = Doctor::diagnose(
        [plugin('vacio', PluginStatus::Uninitialized)],
        [],
        ['core/vacio' => new Usage(UsageKind::None)],
        new ConfigReport([], [], []),
    );

    expect(summarize($findings))->toBe(['Error core/vacio']);
});

it('agrupa los require faltantes y decide la gravedad', function () {
    $report = new ConfigReport([], [], [
        missingRef('top', 'init.lua', 3, active: true),
        missingRef('soft', 'lua/a.lua', 9, active: true, soft: true),
        missingRef('soft.sub', 'lua/a.lua', 12, active: true, soft: true),
        missingRef('dead', 'lua/dead.lua', 1, active: false),
        missingRef('config.nope', 'init.lua', 5, active: true, own: true),
    ]);

    $findings = Doctor::diagnose([], [], [], $report);

    expect(summarize($findings))->toBe([
        'Error init.lua:3',
        'Error init.lua:5',
        'Warning lua/a.lua:9, 12',
        'Info lua/dead.lua:1',
    ])
        ->and($findings[0]->message)->toContain('Neovim falla al cargar ese archivo')
        ->and($findings[1]->message)->toContain('no existe lua/config/nope.lua')
        ->and($findings[1]->hint)->toBe('crea ese archivo o quita el require')
        ->and($findings[2]->message)->toContain('falla cuando se ejecute')
        ->and($findings[3]->hint)->toBeNull();
});

it('reporta cambios locales, restos en .git/modules y categorías vacías', function () {
    $findings = Doctor::diagnose(
        [plugin('a')],
        [],
        ['core/a' => new Usage(UsageKind::Config)],
        new ConfigReport([], [], []),
        dirty: ['core/a' => 2],
        orphanModules: ['pack/old/start/x'],
        emptyCategories: ['vacia'],
    );

    expect(summarize($findings))->toBe(['Warning core/a', 'Warning pack/old/start/x', 'Info pack/vacia'])
        ->and($findings[0]->message)->toContain('2 archivo(s)');
});

it('ordena por gravedad', function () {
    expect(Level::Error->value < Level::Warning->value && Level::Warning->value < Level::Info->value)->toBeTrue()
        ->and(Level::Warning->label())->toBe('Avisos');
});
