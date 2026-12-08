<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Resuelve un módulo de `require` como lo hace Neovim: primero tu config
 * (`lua/<a>/<b>.lua` o `lua/<a>/<b>/init.lua`) y luego los plugins.
 */
final readonly class ModuleIndex
{
    /** Módulos de LuaJIT / Lua y de Neovim que no vienen de ningún plugin. */
    private const array BUILTIN = [
        'vim', 'jit', 'ffi', 'bit', 'string', 'table', 'os', 'io', 'math',
        'coroutine', 'debug', 'package', 'utf8', 'lpeg', 'luv', 'mpack',
        'table.new', 'table.clear', 'string.buffer',
    ];

    /**
     * @param array<string, string> $pluginDirs id => carpeta absoluta del plugin
     * @param array<string, list<string>> $pluginModules id => raíces de módulos en lua/
     */
    public function __construct(
        private string $configRoot,
        private array $pluginDirs,
        private array $pluginModules,
    ) {
    }

    public static function isBuiltin(string $module): bool
    {
        return in_array($module, self::BUILTIN, true)
            || str_starts_with($module, 'vim.')
            || str_starts_with($module, 'jit.');
    }

    /** Archivo (relativo a la config) que define $module en tu propio lua/, o null. */
    public function configFile(string $module): ?string
    {
        return self::fileIn($this->configRoot, $module);
    }

    /**
     * Plugins que definen $module: los que tienen su raíz en lua/ y, si son
     * varios (p. ej. catppuccin también trae lua/lualine/themes/), los que
     * tienen el archivo exacto.
     *
     * @return list<string> ids
     */
    public function owners(string $module): array
    {
        $root = explode('.', $module)[0];

        $byRoot = [];
        foreach ($this->pluginModules as $id => $roots) {
            if (in_array($root, $roots, true)) {
                $byRoot[] = (string) $id;
            }
        }

        if (count($byRoot) < 2) {
            return $byRoot;
        }

        $exact = array_values(array_filter(
            $byRoot,
            fn (string $id): bool => isset($this->pluginDirs[$id]) && self::fileIn($this->pluginDirs[$id], $module) !== null,
        ));

        return $exact !== [] ? $exact : $byRoot;
    }

    private static function fileIn(string $base, string $module): ?string
    {
        $path = 'lua/' . str_replace('.', '/', $module);

        foreach (["{$path}.lua", "{$path}/init.lua"] as $candidate) {
            if (is_file("{$base}/{$candidate}")) {
                return $candidate;
            }
        }

        return null;
    }
}
