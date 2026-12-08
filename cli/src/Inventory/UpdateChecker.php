<?php

declare(strict_types=1);

namespace Stix\Inventory;

use Stix\Concurrency\ProcessPool;
use Stix\Git\Repository;
use Stix\Plugin\InstalledPlugin;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Busca actualizaciones: `git fetch` en paralelo (red) y después compara
 * HEAD con origin/HEAD (local). No cambia el código de ningún plugin.
 */
final class UpdateChecker
{
    private ?ProcessPool $pool = null;

    public function __construct(private readonly Repository $repo)
    {
    }

    /**
     * @param list<InstalledPlugin> $plugins
     * @param null|callable(InstalledPlugin, ?string): void $onFetched se llama al terminar cada fetch (con el error, si hubo)
     * @return array<string, UpdateStatus> id => estado (solo los que tienen clon)
     */
    public function check(array $plugins, int $jobs, ?callable $onFetched = null): array
    {
        $byPath = [];
        $this->pool = new ProcessPool(max(1, $jobs));
        foreach ($plugins as $plugin) {
            if ($plugin->status->hasCheckout() && file_exists($this->repo->absolute("{$plugin->path()}/.git"))) {
                $byPath[$plugin->path()] = $plugin;
                $this->pool->add($plugin->path(), $this->repo->fetchProcess($plugin->path()));
            }
        }

        $errors = [];
        $this->pool->run(static function (string $path, Process $process, ?\Throwable $error) use ($byPath, $onFetched, &$errors): void {
            $message = null;
            if ($error instanceof ProcessTimedOutException) {
                $message = sprintf('sin respuesta en %d s', (int) $process->getTimeout());
            } elseif ($error !== null) {
                $message = $error->getMessage();
            } elseif (!$process->isSuccessful()) {
                $message = self::fetchError($process);
            }

            if ($message !== null) {
                $errors[$path] = $message;
            }

            if ($onFetched !== null) {
                $onFetched($byPath[$path], $message);
            }
        });
        $this->pool = null;

        $statuses = [];
        foreach ($byPath as $path => $plugin) {
            if (isset($errors[$path])) {
                $statuses[$plugin->id()] = new UpdateStatus(error: $errors[$path]);
                continue;
            }

            $behind = $this->repo->behind($path);
            $statuses[$plugin->id()] = new UpdateStatus(behind: $behind['commits'], latestTag: $behind['tag']);
        }

        return $statuses;
    }

    /**
     * Detiene los fetch en curso (Ctrl+C).
     *
     * @return list<string> rutas que no terminaron
     */
    public function stop(): array
    {
        return $this->pool?->stop() ?? [];
    }

    private static function fetchError(Process $process): string
    {
        $output = trim($process->getErrorOutput()) ?: trim($process->getOutput());
        $lines = preg_split('/\R/', $output, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $last = trim((string) end($lines));

        return match (true) {
            str_contains($output, 'terminal prompts disabled') => 'el repo no existe o es privado',
            str_contains($output, 'Could not resolve host') => 'sin conexión',
            $last !== '' => preg_replace('/^fatal:\s*/', '', $last) ?? $last,
            default => "git fetch salió con código {$process->getExitCode()}",
        };
    }
}
