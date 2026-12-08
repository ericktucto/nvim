<?php

declare(strict_types=1);

use Stix\Git\Repository;
use Stix\Inventory\Inventory;
use Stix\Inventory\PluginNotFoundException;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Stix\Support\Filesystem;
use Stix\Tests\Support\GitSandbox;

beforeEach(function () {
    $this->sandbox = GitSandbox::create(['ok', 'suelto', 'movido', 'vacio', 'borrado']);
    $this->inventory = new Inventory(Repository::discover($this->sandbox->root));
});

afterEach(function () {
    $this->sandbox->destroy();
});

/**
 * @param list<InstalledPlugin> $plugins
 * @return array<string, string>
 */
function statuses(array $plugins): array
{
    return array_column(array_map(static fn (InstalledPlugin $p): array => [$p->id(), $p->status->value], $plugins), 1, 0);
}

it('reconoce los 5 estados de un plugin', function () {
    $sandbox = $this->sandbox;
    $sandbox->install('core', 'ok');
    $sandbox->install('extra', 'suelto', registered: false);
    $movido = $sandbox->install('core', 'movido');
    $sandbox->install('core', 'vacio', loading: 'opt');
    $borrado = $sandbox->install('core', 'borrado');

    $sandbox->gitIn($sandbox->path($movido), 'commit', '-q', '--allow-empty', '-m', 'local');
    $sandbox->git('submodule', 'deinit', '-q', '-f', 'pack/core/opt/vacio');
    Filesystem::remove($sandbox->path($borrado));

    $plugins = $this->inventory->scan();

    expect(statuses($plugins))->toBe([
        'core/borrado' => 'missing',
        'core/movido' => 'modified',
        'core/ok' => 'ok',
        'core/vacio' => 'uninitialized',
        'extra/suelto' => 'unregistered',
    ]);

    $ok = Inventory::find($plugins, 'ok');
    expect($ok->url)->toBe($sandbox->url('ok'))
        ->and($ok->head)->toMatch('/^[0-9a-f]{40}$/')
        ->and($ok->registeredSha)->toBe($ok->head)
        ->and($ok->date)->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and(Inventory::find($plugins, 'suelto')->url)->toBe($sandbox->url('suelto'))
        ->and(Inventory::find($plugins, 'vacio')->loading)->toBe('opt');
});

it('lee la versión desde los tags del plugin', function () {
    $this->sandbox->gitIn("{$this->sandbox->tmp}/fixtures/ok", 'tag', 'v1.2.0');
    $this->sandbox->commitFixture('ok', ['CHANGELOG.md' => 'x']);
    $this->sandbox->install('core', 'ok');

    expect(Inventory::find($this->inventory->scan(), 'ok')->version())->toBe('v1.2.0+1');
});

it('busca por nombre o categoría/nombre y sugiere si no lo encuentra', function () {
    $this->sandbox->install('core', 'ok');
    $this->sandbox->install('extra', 'ok', registered: false);
    $plugins = $this->inventory->scan();

    expect(Inventory::find($plugins, 'extra/ok')->category)->toBe('extra')
        ->and(fn () => Inventory::find($plugins, 'ok'))->toThrow(PluginNotFoundException::class, 'ambiguo')
        ->and(fn () => Inventory::find($plugins, 'okk'))->toThrow(PluginNotFoundException::class, '¿Quisiste decir: core/ok, extra/ok?');
});

it('ve cambios locales, restos en .git/modules y categorías vacías', function () {
    $path = $this->sandbox->install('core', 'ok');
    file_put_contents($this->sandbox->path("{$path}/README.md"), 'cambiado');

    $this->sandbox->install('old', 'borrado');
    $this->sandbox->git('rm', '-q', '-f', 'pack/old/start/borrado');
    // según la versión, git rm deja o no la carpeta de la categoría
    if (!is_dir($this->sandbox->path('pack/old/start'))) {
        mkdir($this->sandbox->path('pack/old/start'), recursive: true);
    }

    $plugins = $this->inventory->scan();

    expect($this->inventory->dirty($plugins))->toBe(['core/ok' => 1])
        ->and($this->inventory->orphanModules())->toBe(['pack/old/start/borrado'])
        ->and($this->inventory->emptyCategories())->toBe(['old'])
        ->and(Inventory::names($this->sandbox->root))->toBe(['ok', 'core/ok']);
});
