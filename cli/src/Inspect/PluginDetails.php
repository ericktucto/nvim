<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Lo que se sabe de un plugin leyendo sus archivos.
 */
final readonly class PluginDetails
{
    /** Carpetas del runtimepath que Neovim usa por sí solo, sin `require`. */
    public const array RUNTIME_DIRS = ['plugin', 'ftplugin', 'ftdetect', 'syntax', 'indent', 'autoload', 'after', 'queries'];

    /**
     * @param list<string> $modules raíces de módulos Lua (lo que va en require)
     * @param list<string> $commands comandos Ex, sin ":"
     * @param list<string> $helpFiles archivos de doc/ (sin extensión)
     * @param list<string> $colorschemes temas de colors/
     * @param list<string> $runtimeDirs carpetas de RUNTIME_DIRS que tiene
     */
    public function __construct(
        public ?string $description = null,
        public ?string $readme = null,
        public ?string $license = null,
        public array $modules = [],
        public array $commands = [],
        public array $helpFiles = [],
        public array $colorschemes = [],
        public array $runtimeDirs = [],
    ) {
    }

    /** Un repo sin lua/, colors/ ni carpetas de runtime no aporta nada a Neovim (p. ej. un servidor LSP). */
    public function looksLikePlugin(): bool
    {
        return $this->modules !== [] || $this->runtimeDirs !== [] || $this->colorschemes !== [];
    }
}
