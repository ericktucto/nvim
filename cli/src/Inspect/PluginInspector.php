<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Lee la carpeta de un plugin (sin git): README, licencia, módulos Lua,
 * comandos, ayuda y temas.
 */
final class PluginInspector
{
    public static function inspect(string $dir): PluginDetails
    {
        if (!is_dir($dir)) {
            return new PluginDetails();
        }

        $readme = ReadmeSummary::find($dir);
        $licenseFile = LicenseDetector::find($dir);

        return new PluginDetails(
            description: $readme !== null ? ReadmeSummary::firstParagraph((string) file_get_contents($readme)) : null,
            readme: $readme,
            license: $licenseFile !== null
                ? (LicenseDetector::detect((string) file_get_contents($licenseFile)) ?? basename($licenseFile))
                : null,
            modules: self::modules($dir),
            commands: CommandFinder::find($dir),
            helpFiles: self::basenames("{$dir}/doc", ['txt']),
            colorschemes: self::basenames("{$dir}/colors", ['vim', 'lua']),
            runtimeDirs: array_values(array_filter(
                PluginDetails::RUNTIME_DIRS,
                static fn (string $sub): bool => is_dir("{$dir}/{$sub}"),
            )),
        );
    }

    /**
     * Raíces de módulos en lua/: `lua/gitsigns/` o `lua/gitsigns.lua` → "gitsigns".
     *
     * @return list<string>
     */
    public static function modules(string $dir): array
    {
        if (!is_dir("{$dir}/lua")) {
            return [];
        }

        $modules = [];
        foreach (scandir("{$dir}/lua") ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = "{$dir}/lua/{$entry}";
            if (is_dir($path) && CommandFinder::files($path, ['lua']) !== []) {
                $modules[] = $entry;
            } elseif (is_file($path) && str_ends_with($entry, '.lua')) {
                $modules[] = substr($entry, 0, -4);
            }
        }

        $modules = array_values(array_unique($modules));
        sort($modules);

        return $modules;
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    private static function basenames(string $dir, array $extensions): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $names = [];
        foreach (scandir($dir) ?: [] as $entry) {
            $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($extension, $extensions, true) && is_file("{$dir}/{$entry}")) {
                $names[] = pathinfo($entry, PATHINFO_FILENAME);
            }
        }

        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }
}
