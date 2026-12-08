<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Análisis estático de tu config de Neovim.
 *
 * Sabe qué archivos se cargan siguiendo las reglas de Neovim: init.lua (o
 * init.vim) y todo lo que hay en plugin/, after/, ftplugin/, lsp/… se carga
 * solo; un archivo de lua/ se carga solo si un archivo cargado lo requiere.
 */
final readonly class ConfigAnalyzer
{
    /** Carpetas de tu config que Neovim carga sin `require`. */
    public const array ROOT_DIRS = ['plugin', 'after', 'ftplugin', 'ftdetect', 'syntax', 'indent', 'lsp', 'colors', 'autoload'];

    /** `:Cmd`, `<cmd>Cmd`, vim.cmd("Cmd …"), vim.cmd [[Cmd]] y vim.cmd.Cmd() */
    private const string COMMAND = '/(?:(?<![\w)\]])[:]|<[cC][mM][dD]>|vim\.cmd\s*\(?\s*(?:\[\[|["\'])\s*:?|vim\.cmd\.)\s*([A-Z][A-Za-z0-9_]*)/';
    private const string COLORSCHEME = '/\bcolorscheme\s*\(?\s*["\']?\s*([\w\-.]+)/';

    /**
     * @param array<string, list<string>> $commands id del plugin => comandos que define
     * @param array<string, list<string>> $colorschemes id del plugin => temas de colors/
     */
    public function __construct(
        private string $root,
        private ModuleIndex $modules,
        private array $commands = [],
        private array $colorschemes = [],
    ) {
    }

    public function analyze(): ConfigReport
    {
        $files = $this->files();
        $active = $this->activeFiles($files);

        $commandOwners = self::invert($this->commands);
        $schemeOwners = self::invert($this->colorschemes);

        $references = [];
        $missing = [];

        foreach ($files as $file) {
            $source = (string) file_get_contents("{$this->root}/{$file}");
            $language = LuaRequires::language($file);
            $isActive = isset($active[$file]);

            foreach (LuaRequires::parse($source, $language) as $require) {
                $module = $require['module'];
                if (ModuleIndex::isBuiltin($module) || $this->modules->configFile($module) !== null) {
                    continue;
                }

                $ref = new Reference(
                    $file,
                    $require['line'],
                    Reference::REQUIRE,
                    $module,
                    $this->modules->owners($module),
                    $isActive,
                    $require['soft'],
                    $this->isOwnNamespace($module),
                );
                if ($ref->plugins === []) {
                    $missing[] = $ref;
                } else {
                    $references[] = $ref;
                }
            }

            foreach (LuaRequires::codeLines($source, $language) as $number => $line) {
                preg_match_all(self::COMMAND, $line, $m);
                foreach (array_unique($m[1]) as $command) {
                    if (isset($commandOwners[$command])) {
                        $references[] = new Reference($file, $number, Reference::COMMAND, $command, $commandOwners[$command], $isActive);
                    }
                }

                preg_match_all(self::COLORSCHEME, $line, $m);
                foreach (array_unique($m[1]) as $scheme) {
                    if (isset($schemeOwners[$scheme])) {
                        $references[] = new Reference($file, $number, Reference::COLORSCHEME, $scheme, $schemeOwners[$scheme], $isActive);
                    }
                }
            }
        }

        $status = [];
        foreach ($files as $file) {
            $status[$file] = isset($active[$file]);
        }

        return new ConfigReport($status, $references, $missing);
    }

    /** ¿La raíz del módulo es una carpeta o archivo de tu propio lua/? */
    private function isOwnNamespace(string $module): bool
    {
        $root = explode('.', $module)[0];

        return is_dir("{$this->root}/lua/{$root}") || is_file("{$this->root}/lua/{$root}.lua");
    }

    /**
     * Archivos .lua y .vim de la config (relativos), sin pack/ ni carpetas ajenas.
     *
     * @return list<string>
     */
    private function files(): array
    {
        $files = [];
        foreach (['init.lua', 'init.vim'] as $init) {
            if (is_file("{$this->root}/{$init}")) {
                $files[] = $init;
            }
        }

        foreach ([...self::ROOT_DIRS, 'lua'] as $dir) {
            foreach (CommandFinder::files("{$this->root}/{$dir}", ['lua', 'vim']) as $path) {
                $files[] = substr($path, strlen($this->root) + 1);
            }
        }

        return $files;
    }

    /**
     * Los archivos que Neovim termina cargando: las raíces, todo lo que
     * requieren (de forma transitiva) y los lsp/<servidor>.lua de los
     * servidores que se activan con vim.lsp.enable().
     *
     * @param list<string> $files
     * @return array<string, true>
     */
    private function activeFiles(array $files): array
    {
        $active = [];
        $queue = [];
        foreach ($files as $file) {
            if (!str_starts_with($file, 'lua/') && self::lspServer($file) === null) {
                $active[$file] = true;
                $queue[] = $file;
            }
        }

        $enabled = [];
        while ($queue !== []) {
            $file = array_shift($queue);
            $language = LuaRequires::language($file);
            $source = (string) file_get_contents("{$this->root}/{$file}");

            foreach (LuaRequires::parse($source, $language) as $require) {
                $target = $this->modules->configFile($require['module']);
                if ($target !== null && !isset($active[$target])) {
                    $active[$target] = true;
                    $queue[] = $target;
                }
            }

            foreach (LuaRequires::codeLines($source, $language) as $line) {
                foreach (self::enabledServers($line) as $server) {
                    $enabled[$server] = true;
                }
            }

            // un servidor activado carga su lsp/<servidor>.lua (y after/lsp/)
            foreach ($files as $candidate) {
                $server = self::lspServer($candidate);
                if ($server !== null && isset($enabled[$server]) && !isset($active[$candidate])) {
                    $active[$candidate] = true;
                    $queue[] = $candidate;
                }
            }
        }

        return $active;
    }

    /** Nombre del servidor si $file es lsp/<servidor>.lua o after/lsp/<servidor>.lua. */
    private static function lspServer(string $file): ?string
    {
        return preg_match('#^(?:after/)?lsp/([^/]+)\.lua$#', $file, $m) === 1 ? $m[1] : null;
    }

    /**
     * Servidores de vim.lsp.enable("x") o vim.lsp.enable({ "x", "y" }).
     *
     * @return list<string>
     */
    private static function enabledServers(string $line): array
    {
        if (preg_match_all('/vim\.lsp\.enable\s*\(?\s*(\{[^}]*\}|"[^"]+"|\'[^\']+\')/', $line, $calls) === 0) {
            return [];
        }

        $servers = [];
        foreach ($calls[1] as $argument) {
            preg_match_all('/["\']([^"\']+)["\']/', $argument, $names);
            array_push($servers, ...$names[1]);
        }

        return $servers;
    }

    /**
     * @param array<string, list<string>> $byPlugin
     * @return array<string, list<string>> nombre => ids de plugins
     */
    private static function invert(array $byPlugin): array
    {
        $owners = [];
        foreach ($byPlugin as $id => $names) {
            foreach ($names as $name) {
                $owners[$name][] = (string) $id;
            }
        }

        return $owners;
    }
}
