<?php

declare(strict_types=1);

namespace Stix\Inventory;

use Stix\Concurrency\ProcessPool;
use Stix\Git\Repository;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Symfony\Component\Process\Process;

/**
 * Qué plugins hay en pack/<categoria>/<start|opt>/<nombre>, cruzado con
 * .gitmodules y con el commit registrado en el índice.
 */
final readonly class Inventory
{
    private const string PATH_PATTERN = '#^pack/([^/]+)/(start|opt)/([^/]+)$#';

    public function __construct(
        private Repository $repo,
        private int $jobs = 8,
    ) {
    }

    /**
     * @return list<InstalledPlugin> ordenados por categoría y nombre
     */
    public function scan(): array
    {
        $submodules = $this->repo->submodules();
        $gitlinks = $this->repo->gitlinks('pack');

        $paths = [];
        foreach (self::directories($this->repo->root) as $path) {
            $paths[$path] = true;
        }
        foreach (array_keys($submodules) as $path) {
            if (preg_match(self::PATH_PATTERN, $path) === 1) {
                $paths[$path] = true;
            }
        }

        $heads = $this->heads(array_keys($paths));

        $plugins = [];
        foreach (array_keys($paths) as $path) {
            preg_match(self::PATH_PATTERN, $path, $m);
            [, $category, $loading, $name] = $m + ['', '', '', ''];

            $registered = array_key_exists($path, $submodules);
            $isDir = is_dir($this->repo->absolute($path));
            $hasGit = $isDir && file_exists($this->repo->absolute("{$path}/.git"));
            $head = $heads[$path] ?? null;
            $registeredSha = $gitlinks[$path] ?? null;

            $status = match (true) {
                !$registered => PluginStatus::Unregistered,
                !$isDir => PluginStatus::Missing,
                !$hasGit => PluginStatus::Uninitialized,
                $head !== null && $registeredSha !== null && $head['sha'] !== $registeredSha => PluginStatus::Modified,
                default => PluginStatus::Ok,
            };

            $plugins[] = new InstalledPlugin(
                category: $category,
                name: $name,
                status: $status,
                loading: $loading,
                url: $registered ? $submodules[$path] : ($hasGit ? $this->repo->remoteUrl($path) : null),
                registeredSha: $registeredSha,
                head: $head['sha'] ?? null,
                date: $head['date'] ?? null,
                describe: $head['describe'] ?? null,
            );
        }

        usort($plugins, static fn (InstalledPlugin $a, InstalledPlugin $b): int => [$a->category, $a->name] <=> [$b->category, $b->name]);

        return $plugins;
    }

    /**
     * Plugins con archivos modificados dentro de su clon (revisados en paralelo).
     *
     * @param list<InstalledPlugin> $plugins
     * @return array<string, int> id => cantidad de archivos con cambios
     */
    public function dirty(array $plugins): array
    {
        $pool = new ProcessPool(max(1, $this->jobs));
        $byPath = [];
        foreach ($plugins as $plugin) {
            if ($plugin->status->hasCheckout() && file_exists($this->repo->absolute("{$plugin->path()}/.git"))) {
                $pool->add($plugin->path(), $this->repo->dirtyProcess($plugin->path()));
                $byPath[$plugin->path()] = $plugin->id();
            }
        }

        $dirty = [];
        $pool->run(static function (string $path, Process $process, ?\Throwable $error) use (&$dirty, $byPath): void {
            if ($error !== null || !$process->isSuccessful()) {
                return;
            }

            $count = count(preg_split('/\R/', trim($process->getOutput()), flags: PREG_SPLIT_NO_EMPTY) ?: []);
            if ($count > 0) {
                $dirty[$byPath[$path]] = $count;
            }
        });

        return $dirty;
    }

    /**
     * Restos en .git/modules/pack/... de submódulos que ya no están en .gitmodules.
     *
     * @return list<string> rutas pack/<categoria>/<start|opt>/<nombre>
     */
    public function orphanModules(): array
    {
        $modules = $this->repo->modulesDir();
        $registered = $this->repo->submodules();

        $orphans = [];
        foreach (['start', 'opt'] as $loading) {
            foreach (glob("{$modules}/pack/*/{$loading}/*", GLOB_ONLYDIR) ?: [] as $dir) {
                $path = substr($dir, strlen($modules) + 1);
                if (!array_key_exists($path, $registered)) {
                    $orphans[] = $path;
                }
            }
        }

        sort($orphans);

        return $orphans;
    }

    /**
     * Carpetas pack/<categoria> sin ningún plugin.
     *
     * @return list<string> categorías
     */
    public function emptyCategories(): array
    {
        $empty = [];
        foreach (glob("{$this->repo->root}/pack/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $plugins = [...(glob("{$dir}/start/*", GLOB_ONLYDIR) ?: []), ...(glob("{$dir}/opt/*", GLOB_ONLYDIR) ?: [])];
            if ($plugins === []) {
                $empty[] = basename($dir);
            }
        }

        return $empty;
    }

    /**
     * Busca por `nombre` o `categoria/nombre`.
     *
     * @param list<InstalledPlugin> $plugins
     * @throws PluginNotFoundException si no existe o si el nombre es ambiguo
     */
    public static function find(array $plugins, string $query): InstalledPlugin
    {
        $query = trim($query, " /");
        $field = str_contains($query, '/')
            ? static fn (InstalledPlugin $p): string => $p->id()
            : static fn (InstalledPlugin $p): string => $p->name;

        $matches = array_values(array_filter($plugins, static fn (InstalledPlugin $p): bool => $field($p) === $query));
        if ($matches === []) {
            $matches = array_values(array_filter(
                $plugins,
                static fn (InstalledPlugin $p): bool => strcasecmp($field($p), $query) === 0,
            ));
        }

        if (count($matches) === 1) {
            return $matches[0];
        }

        if ($matches !== []) {
            throw new PluginNotFoundException($query, array_map(static fn (InstalledPlugin $p): string => $p->id(), $matches), ambiguous: true);
        }

        throw new PluginNotFoundException($query, self::similar($plugins, $query, $field));
    }

    /**
     * Nombres e ids de los plugins en disco, sin llamar a git (para el autocompletado).
     *
     * @return list<string>
     */
    public static function names(string $root): array
    {
        $names = [];
        foreach (self::directories($root) as $path) {
            if (preg_match(self::PATH_PATTERN, $path, $m) === 1) {
                $names[] = $m[3];
                $names[] = "{$m[1]}/{$m[3]}";
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Carpetas pack/<categoria>/<start|opt>/<nombre> (rutas relativas).
     *
     * @return list<string>
     */
    private static function directories(string $root): array
    {
        $dirs = [];
        foreach (['start', 'opt'] as $loading) {
            foreach (glob("{$root}/pack/*/{$loading}/*", GLOB_ONLYDIR) ?: [] as $dir) {
                $dirs[] = substr($dir, strlen($root) + 1);
            }
        }

        return $dirs;
    }

    /**
     * HEAD de cada clon, leídos en paralelo.
     *
     * @param list<string> $paths
     * @return array<string, array{sha: string, date: ?string, describe: ?string}>
     */
    private function heads(array $paths): array
    {
        $pool = new ProcessPool(max(1, $this->jobs));
        foreach ($paths as $path) {
            // sin .git propio, git subiría al superproyecto y daría su HEAD
            if (file_exists($this->repo->absolute("{$path}/.git"))) {
                $pool->add($path, $this->repo->headProcess($path));
            }
        }

        $heads = [];
        $pool->run(static function (string $path, Process $process, ?\Throwable $error) use (&$heads): void {
            if ($error !== null || !$process->isSuccessful()) {
                return;
            }

            [$sha, $date, $describe] = explode("\x1f", trim($process->getOutput())) + ['', '', ''];
            if ($sha !== '') {
                $heads[$path] = [
                    'sha' => $sha,
                    'date' => $date !== '' ? $date : null,
                    'describe' => $describe !== '' ? $describe : null,
                ];
            }
        });

        return $heads;
    }

    /**
     * @param list<InstalledPlugin> $plugins
     * @param \Closure(InstalledPlugin): string $field
     * @return list<string>
     */
    private static function similar(array $plugins, string $query, \Closure $field): array
    {
        $scored = [];
        foreach ($plugins as $plugin) {
            $value = strtolower($field($plugin));
            $needle = strtolower($query);
            $distance = levenshtein($needle, $value);

            if (str_contains($value, $needle) || $distance <= max(2, intdiv(strlen($needle), 3))) {
                $scored[$plugin->id()] = str_contains($value, $needle) ? 0 : $distance;
            }
        }

        asort($scored);

        return array_slice(array_keys($scored), 0, 3);
    }
}
