<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Comandos Ex (`:Gitsigns`) que define un plugin. Es aproximado: los busca en
 * los tags de su ayuda (`*:Comando*`), en `nvim_create_user_command("Comando"`
 * y en `command! Comando` de sus scripts. Un comando creado con un nombre
 * armado en tiempo de ejecución no se ve.
 */
final class CommandFinder
{
    /**
     * @return list<string> nombres sin ":" ordenados
     */
    public static function find(string $dir): array
    {
        $commands = [];

        foreach (self::files("{$dir}/doc", ['txt']) as $file) {
            preg_match_all('/\*:([A-Z][A-Za-z0-9_]*)\*/', (string) file_get_contents($file), $m);
            array_push($commands, ...$m[1]);
        }

        foreach ([...self::files("{$dir}/plugin", ['lua', 'vim']), ...self::files("{$dir}/lua", ['lua'])] as $file) {
            array_push($commands, ...self::fromSource((string) file_get_contents($file)));
        }

        $commands = array_values(array_unique($commands));
        sort($commands);

        return $commands;
    }

    /**
     * @return list<string>
     */
    public static function fromSource(string $source): array
    {
        preg_match_all('/create_user_command\s*\(\s*["\']([A-Z][A-Za-z0-9_]*)["\']/', $source, $lua);
        preg_match_all('/^\s*com(?:mand|man|ma|m)?!?\s+(?:-\S+\s+)*([A-Z][A-Za-z0-9_]*)/m', $source, $vim);

        return [...$lua[1], ...$vim[1]];
    }

    /**
     * Archivos con alguna de $extensions bajo $dir, recursivo.
     *
     * @param list<string> $extensions
     * @return list<string>
     */
    public static function files(string $dir, array $extensions): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
