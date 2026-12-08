<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Decide cómo se usa cada plugin, combinando las referencias de tu config
 * con los `require` entre plugins.
 */
final readonly class UsageResolver
{
    /**
     * @param array<string, string> $pluginDirs id => carpeta absoluta (solo los que tienen código)
     * @param array<string, PluginDetails> $details id => metadatos
     */
    public function __construct(
        private array $pluginDirs,
        private array $details,
        private ModuleIndex $modules,
    ) {
    }

    /**
     * @return array<string, Usage> id => uso
     */
    public function resolve(ConfigReport $report): array
    {
        $graph = $this->dependencies();

        // Plugins en uso: los que tu config usa en archivos que se cargan, y de
        // ahí todo lo que ellos requieren (de forma transitiva).
        $alive = [];
        $queue = [];
        foreach (array_keys($this->details) as $id) {
            $id = (string) $id;
            foreach ($report->referencesTo($id) as $ref) {
                if ($ref->active) {
                    $alive[$id] = true;
                    $queue[] = $id;
                    break;
                }
            }
        }

        $hard = [];
        $soft = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            foreach ($graph[$id] ?? [] as $dependency => $isHard) {
                $dependency = (string) $dependency;
                if ($isHard) {
                    $hard[$dependency][$id] = true;
                } else {
                    $soft[$dependency][$id] = true;
                }

                if (!isset($alive[$dependency])) {
                    $alive[$dependency] = true;
                    $queue[] = $dependency;
                }
            }
        }

        $usages = [];
        foreach ($this->details as $id => $details) {
            $id = (string) $id;
            $references = $report->referencesTo($id);
            $dependents = array_keys($hard[$id] ?? []);
            $optional = array_keys(array_diff_key($soft[$id] ?? [], $hard[$id] ?? []));
            sort($dependents);
            sort($optional);

            $kind = match (true) {
                array_filter($references, static fn (Reference $ref): bool => $ref->active) !== [] => UsageKind::Config,
                $dependents !== [] => UsageKind::Dependency,
                $optional !== [] => UsageKind::Optional,
                $references !== [] => UsageKind::Inactive,
                $details->colorschemes !== [] => UsageKind::Theme,
                $details->modules === [] && $details->runtimeDirs !== [] => UsageKind::Runtime,
                !$details->looksLikePlugin() => UsageKind::NotAPlugin,
                default => UsageKind::None,
            };

            $usages[$id] = new Usage($kind, $references, array_map('strval', $dependents), array_map('strval', $optional));
        }

        return $usages;
    }

    /**
     * Qué plugins requiere cada plugin, leyendo su lua/, plugin/ y after/.
     *
     * @return array<string, array<string, bool>> id => [dependencia => la requiere al cargarse]
     */
    private function dependencies(): array
    {
        $graph = [];
        foreach ($this->pluginDirs as $id => $dir) {
            $id = (string) $id;
            $files = [
                ...CommandFinder::files("{$dir}/lua", ['lua']),
                ...CommandFinder::files("{$dir}/plugin", ['lua', 'vim']),
                ...CommandFinder::files("{$dir}/after", ['lua', 'vim']),
            ];

            foreach ($files as $file) {
                $source = (string) file_get_contents($file);
                foreach (LuaRequires::parse($source, LuaRequires::language($file)) as $require) {
                    if (ModuleIndex::isBuiltin($require['module'])) {
                        continue;
                    }

                    $owners = $this->modules->owners($require['module']);
                    // un require a su propio espacio de nombres es interno, aunque
                    // otro plugin comparta la raíz (catppuccin trae lua/lualine/)
                    if (in_array($id, $owners, true)) {
                        continue;
                    }

                    foreach ($owners as $owner) {
                        $graph[$id][$owner] = ($graph[$id][$owner] ?? false) || !$require['soft'];
                    }
                }
            }
        }

        return $graph;
    }
}
