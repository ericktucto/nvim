<?php

declare(strict_types=1);

namespace Stix\Doctor;

use Stix\Inspect\ConfigReport;
use Stix\Inspect\PluginDetails;
use Stix\Inspect\Reference;
use Stix\Inspect\Usage;
use Stix\Inspect\UsageKind;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;

/**
 * Revisa el estado de los plugins y de tu config. No toca nada: solo describe
 * los problemas y cómo arreglarlos.
 */
final class Doctor
{
    /**
     * @param list<InstalledPlugin> $plugins
     * @param array<string, PluginDetails> $details id => metadatos
     * @param array<string, Usage> $usages id => uso
     * @param array<string, int> $dirty id => archivos con cambios locales
     * @param list<string> $orphanModules rutas con restos en .git/modules sin entrada en .gitmodules
     * @param list<string> $emptyCategories carpetas pack/<categoria> sin plugins
     * @return list<Finding> ordenados por gravedad
     */
    public static function diagnose(
        array $plugins,
        array $details,
        array $usages,
        ConfigReport $report,
        array $dirty = [],
        array $orphanModules = [],
        array $emptyCategories = [],
    ): array {
        $findings = [];

        foreach ($plugins as $plugin) {
            array_push($findings, ...self::status($plugin));

            if (($dirty[$plugin->id()] ?? 0) > 0) {
                $findings[] = new Finding(
                    Level::Warning,
                    $plugin->id(),
                    sprintf('tiene %d archivo(s) modificados dentro del plugin', $dirty[$plugin->id()]),
                    "git -C {$plugin->path()} status",
                );
            }

            $usage = $usages[$plugin->id()] ?? null;
            if ($usage !== null && $plugin->status->hasCheckout()) {
                $finding = self::usage($plugin, $usage, $details[$plugin->id()] ?? new PluginDetails());
                if ($finding !== null) {
                    $findings[] = $finding;
                }
            }
        }

        array_push($findings, ...self::missingModules($report->missing));

        foreach ($orphanModules as $path) {
            $findings[] = new Finding(
                Level::Warning,
                $path,
                'quedan restos de un submódulo en .git/modules sin entrada en .gitmodules (impiden volver a agregarlo con stix add)',
                "si ya no los necesitas: rm -rf .git/modules/{$path}",
            );
        }

        foreach ($emptyCategories as $category) {
            $findings[] = new Finding(Level::Info, "pack/{$category}", 'categoría vacía (no tiene plugins)');
        }

        usort($findings, static fn (Finding $a, Finding $b): int => [$a->level->value, $a->subject] <=> [$b->level->value, $b->subject]);

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    private static function status(InstalledPlugin $plugin): array
    {
        $path = $plugin->path();

        return match ($plugin->status) {
            PluginStatus::Unregistered => [new Finding(
                Level::Error,
                $plugin->id(),
                'es un clon sin registrar en .gitmodules: no se descarga al clonar tu config en otra máquina',
                $plugin->url !== null
                    ? "git submodule add {$plugin->url} {$path} && git submodule absorbgitdirs {$path}"
                    : "regístralo con: git submodule add <url> {$path}",
            )],
            PluginStatus::Missing => [new Finding(
                Level::Error,
                $plugin->id(),
                'está en .gitmodules pero falta su carpeta',
                "git submodule update --init {$path}",
            )],
            PluginStatus::Uninitialized => [new Finding(
                Level::Error,
                $plugin->id(),
                'submódulo sin inicializar (la carpeta está vacía)',
                "git submodule update --init {$path}",
            )],
            PluginStatus::Modified => [new Finding(
                Level::Warning,
                $plugin->id(),
                sprintf(
                    'el clon está en %s pero el commit registrado es %s',
                    substr((string) $plugin->head, 0, 7),
                    substr((string) $plugin->registeredSha, 0, 7),
                ),
                "git add {$path} para registrar el commit nuevo, o git submodule update {$path} para volver al registrado",
            )],
            PluginStatus::Ok => [],
        };
    }

    private static function usage(InstalledPlugin $plugin, Usage $usage, PluginDetails $details): ?Finding
    {
        $commands = array_slice($details->commands, 0, 4);
        $commandHint = $commands !== []
            ? 'si lo usas a mano (' . implode(', ', array_map(static fn (string $c): string => ":{$c}", $commands)) . '), está bien; si no, puedes quitarlo'
            : 'si no lo necesitas, puedes quitarlo';

        return match ($usage->kind) {
            UsageKind::None => new Finding(
                Level::Warning,
                $plugin->id(),
                'no se encontró ningún uso en tu config ni en otros plugins',
                $commandHint,
            ),
            UsageKind::Inactive => new Finding(
                Level::Warning,
                $plugin->id(),
                'solo se usa en archivos que no se cargan: ' . implode(', ', self::files($usage->references)),
                $commandHint,
            ),
            UsageKind::NotAPlugin => new Finding(
                Level::Warning,
                $plugin->id(),
                'no tiene lua/, colors/ ni plugin/: no le aporta nada a Neovim (¿es un servidor LSP u otra herramienta?)',
                'si lo necesitas como herramienta externa, instálalo con mason o fuera de pack/',
            ),
            UsageKind::Optional => new Finding(
                Level::Info,
                $plugin->id(),
                'no lo usas directamente; lo usan de forma opcional: ' . implode(', ', $usage->optionalDependents),
            ),
            UsageKind::Theme => new Finding(
                Level::Info,
                $plugin->id(),
                sprintf(
                    'tema (%s); no se ve un `colorscheme` que lo use. Si lo eliges con themery o a mano, está bien',
                    implode(', ', array_slice($details->colorschemes, 0, 3)) . (count($details->colorschemes) > 3 ? ', …' : ''),
                ),
            ),
            UsageKind::Config, UsageKind::Dependency, UsageKind::Runtime => null,
        };
    }

    /**
     * Agrupa los require de módulos faltantes por archivo y raíz del módulo.
     *
     * @param list<Reference> $missing
     * @return list<Finding>
     */
    private static function missingModules(array $missing): array
    {
        /** @var array<string, list<Reference>> $groups */
        $groups = [];
        foreach ($missing as $ref) {
            // un módulo de tu propio lua/ se agrupa por nombre completo: falta un archivo puntual
            $key = $ref->ownNamespace ? $ref->name : explode('.', $ref->name)[0];
            $groups["{$ref->file}\0{$key}"][] = $ref;
        }

        $findings = [];
        foreach ($groups as $refs) {
            $first = $refs[0];
            $root = explode('.', $first->name)[0];
            $lines = implode(', ', array_map(static fn (Reference $ref): string => (string) $ref->line, $refs));
            $topLevel = array_filter($refs, static fn (Reference $ref): bool => !$ref->soft) !== [];

            [$level, $consequence] = match (true) {
                !$first->active => [Level::Info, 'el archivo no se carga'],
                $topLevel => [Level::Error, 'Neovim falla al cargar ese archivo'],
                default => [Level::Warning, 'falla cuando se ejecute ese código'],
            };

            $path = 'lua/' . str_replace('.', '/', $first->name);
            $findings[] = new Finding(
                $level,
                "{$first->file}:{$lines}",
                $first->ownNamespace
                    ? sprintf('require("%s"): no existe %s.lua (ni %s/init.lua) en tu config; %s', $first->name, $path, $path, $consequence)
                    : sprintf('require("%s"): ningún plugin instalado ni tu config define el módulo "%s"; %s', $first->name, $root, $consequence),
                match (true) {
                    $level === Level::Info => null,
                    $first->ownNamespace => 'crea ese archivo o quita el require',
                    default => 'instala el plugin que lo provee o quita esa referencia',
                },
            );
        }

        return $findings;
    }

    /**
     * @param list<Reference> $references
     * @return list<string>
     */
    private static function files(array $references): array
    {
        return array_values(array_unique(array_map(static fn (Reference $ref): string => $ref->file, $references)));
    }
}
