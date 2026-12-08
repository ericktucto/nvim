<?php

declare(strict_types=1);

use Stix\Ai\CachingExplainer;
use Stix\Ai\ExplainerException;
use Stix\Ai\ExplainRequest;
use Stix\Ai\PromptBuilder;
use Stix\Inspect\PluginDetails;
use Stix\Inspect\Reference;
use Stix\Inspect\Usage;
use Stix\Inspect\UsageKind;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Stix\Support\Filesystem;
use Stix\Tests\Support\FakeExplainer;

function explainRequest(string $readme = '# x'): ExplainRequest
{
    return new ExplainRequest(
        plugin: new InstalledPlugin('core', 'gitsigns', PluginStatus::Ok, url: 'https://github.com/lewis6991/gitsigns.nvim', describe: 'v1.0.0'),
        details: new PluginDetails(modules: ['gitsigns'], commands: ['Gitsigns']),
        usage: new Usage(UsageKind::Config, [
            new Reference('lua/core/gitsigns.lua', 1, Reference::REQUIRE, 'gitsigns', ['core/gitsigns'], true),
            new Reference('lua/old.lua', 4, Reference::REQUIRE, 'gitsigns', ['core/gitsigns'], false),
        ]),
        readme: $readme,
        configFiles: [
            'lua/core/gitsigns.lua' => ['content' => 'require("gitsigns").setup()', 'active' => true],
            'lua/old.lua' => ['content' => '-- viejo', 'active' => false],
        ],
    );
}

describe('PromptBuilder', function () {
    it('incluye los datos del plugin, la config y el README', function () {
        $prompt = PromptBuilder::user(explainRequest("# gitsigns\n\nDeep buffer integration"));

        expect($prompt)
            ->toContain('Plugin: gitsigns')
            ->toContain('Repositorio: https://github.com/lewis6991/gitsigns.nvim')
            ->toContain('Versión: v1.0.0')
            ->toContain('Comandos: :Gitsigns')
            ->toContain('Uso detectado: lo usas en tu config')
            ->toContain('require("gitsigns") en lua/old.lua:4 (no se carga)')
            ->toContain("<archivo_config ruta=\"lua/core/gitsigns.lua\" estado=\"se carga\">\nrequire(\"gitsigns\").setup()")
            ->toContain('<archivo_config ruta="lua/old.lua" estado="no se carga">')
            ->toContain("<readme>\n# gitsigns\n\nDeep buffer integration\n</readme>");
    });

    it('es determinista (sirve como clave de caché)', function () {
        expect(PromptBuilder::user(explainRequest()))->toBe(PromptBuilder::user(explainRequest()))
            ->and(PromptBuilder::system())->toContain('español')->toContain('## Cómo lo usas tú');
    });

    it('avisa si no hay README', function () {
        $request = new ExplainRequest(new InstalledPlugin('core', 'x', PluginStatus::Ok), new PluginDetails(), new Usage(UsageKind::None));

        expect(PromptBuilder::user($request))->toContain('<readme>El plugin no tiene README.</readme>');
    });
});

describe('CachingExplainer', function () {
    beforeEach(function () {
        $this->dir = tree() . '/cache';
    });

    afterEach(function () {
        Filesystem::remove(dirname($this->dir));
    });

    it('llama una vez y después responde desde la caché', function () {
        $inner = new FakeExplainer();
        $cache = new CachingExplainer($inner, $this->dir);

        expect(implode('', iterator_to_array($cache->explain(explainRequest()), false)))->toBe('Hola mundo')
            ->and($cache->lastWasCached())->toBeFalse()
            ->and(implode('', iterator_to_array($cache->explain(explainRequest()), false)))->toBe('Hola mundo')
            ->and($cache->lastWasCached())->toBeTrue()
            ->and($inner->calls)->toBe(1)
            ->and($cache->path(explainRequest()))->toMatch('#/cache/core-gitsigns-[0-9a-f]{12}\.md$#');
    });

    it('cambia de clave si cambia el README', function () {
        $cache = new CachingExplainer(new FakeExplainer(), $this->dir);

        expect($cache->path(explainRequest('# a')))->not->toBe($cache->path(explainRequest('# b')));
    });

    it('con refresh ignora la caché', function () {
        iterator_to_array((new CachingExplainer(new FakeExplainer(), $this->dir))->explain(explainRequest()));

        $inner = new FakeExplainer(['Nuevo']);
        $cache = new CachingExplainer($inner, $this->dir, refresh: true);

        expect(implode('', iterator_to_array($cache->explain(explainRequest()), false)))->toBe('Nuevo')
            ->and($inner->calls)->toBe(1)
            ->and(file_get_contents($cache->path(explainRequest())))->toBe('Nuevo');
    });

    it('no guarda nada si la explicación falla', function () {
        $cache = new CachingExplainer(new FakeExplainer(['parcial'], fail: true), $this->dir);

        expect(fn () => iterator_to_array($cache->explain(explainRequest())))->toThrow(ExplainerException::class, 'se cortó')
            ->and($cache->path(explainRequest()))->not->toBeFile();
    });

    it('usa XDG_CACHE_HOME para la carpeta por defecto', function () {
        $previous = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=/tmp/xdg');

        try {
            expect(CachingExplainer::defaultDirectory())->toBe('/tmp/xdg/stix/explain');
        } finally {
            putenv($previous === false ? 'XDG_CACHE_HOME' : "XDG_CACHE_HOME={$previous}");
        }
    });
});
