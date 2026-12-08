<?php

declare(strict_types=1);

namespace Stix\Git;

use Symfony\Component\Process\Process;

/**
 * Operaciones git sobre el superproyecto (el repo de nvim).
 */
final readonly class Repository
{
    private function __construct(public string $root)
    {
    }

    /**
     * @throws GitException si $dir no está dentro de un repo git
     */
    public static function discover(string $dir): self
    {
        if (!is_dir($dir)) {
            throw new GitException("no existe el directorio: {$dir}");
        }

        $process = new Process(['git', 'rev-parse', '--show-toplevel'], $dir);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new GitException("no es un repositorio git: {$dir}");
        }

        return new self(trim($process->getOutput()));
    }

    public function absolute(string $path): string
    {
        return $this->root . '/' . $path;
    }

    /**
     * URLs registradas en .gitmodules.
     *
     * @return list<string>
     */
    public function submoduleUrls(): array
    {
        if (!is_file($this->absolute('.gitmodules'))) {
            return [];
        }

        // exit 1 = no hay coincidencias; no es un error
        $output = $this->git(['config', '-f', '.gitmodules', '--get-regexp', '^submodule\..*\.url$'], [0, 1]);

        $urls = [];
        foreach (preg_split('/\R/', trim($output), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $parts = preg_split('/\s+/', $line, 2);
            if (isset($parts[1])) {
                $urls[] = $parts[1];
            }
        }

        return $urls;
    }

    /**
     * Submódulos de .gitmodules que tienen ruta.
     *
     * @return array<string, string|null> ruta => url (null si no tiene url)
     */
    public function submodules(): array
    {
        if (!is_file($this->absolute('.gitmodules'))) {
            return [];
        }

        $output = $this->git(['config', '-f', '.gitmodules', '--get-regexp', '^submodule\..*\.(path|url)$'], [0, 1]);

        /** @var array<string, array{path?: string, url?: string}> $byName */
        $byName = [];
        foreach (preg_split('/\R/', trim($output), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $parts = preg_split('/\s+/', $line, 2);
            if (!isset($parts[1]) || preg_match('/^submodule\.(.+)\.(path|url)$/', $parts[0], $m) !== 1) {
                continue;
            }
            $byName[$m[1]][$m[2]] = $parts[1];
        }

        $submodules = [];
        foreach ($byName as $entry) {
            if (isset($entry['path'])) {
                $submodules[rtrim($entry['path'], '/')] = $entry['url'] ?? null;
            }
        }

        return $submodules;
    }

    /**
     * Commits registrados en el índice (gitlinks, modo 160000) bajo $prefix.
     *
     * @return array<string, string> ruta => sha
     */
    public function gitlinks(string $prefix): array
    {
        $output = $this->git(['ls-files', '--stage', '--', $prefix]);

        $links = [];
        foreach (preg_split('/\R/', trim($output), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            // <modo> <sha> <etapa>\t<ruta>
            if (preg_match('/^160000 ([0-9a-f]+) \d+\t(.+)$/', $line, $m) === 1) {
                $links[$m[2]] = $m[1];
            }
        }

        return $links;
    }

    /**
     * Proceso (sin iniciar) que imprime `<sha>\x1f<fecha>\x1f<describe>` del HEAD
     * del clon en $path. `describe` queda vacío si el repo no tiene tags.
     */
    public function headProcess(string $path): Process
    {
        return $this->processIn($path, ['log', '-1', '--format=%H%x1f%cs%x1f%(describe:tags)']);
    }

    /** URL del remoto origin del clon en $path, o null si no tiene. */
    public function remoteUrl(string $path): ?string
    {
        $process = $this->processIn($path, ['config', '--get', 'remote.origin.url']);
        $process->run();
        $url = trim($process->getOutput());

        return $process->isSuccessful() && $url !== '' ? $url : null;
    }

    /**
     * Proceso (sin iniciar) que trae los commits y tags nuevos del remoto.
     * Solo actualiza las referencias remotas: no toca el working tree.
     */
    public function fetchProcess(string $path): Process
    {
        $process = $this->processIn($path, ['fetch', '--quiet', '--tags', 'origin']);
        $process->setTimeout(120);

        return $process;
    }

    /**
     * Cuánto va detrás el clon en $path respecto a origin/HEAD (la rama por defecto
     * del remoto, tal como quedó en el último fetch) y qué versión nueva hay.
     *
     * `tag` es el tag de versión más alto (v1.2.3, 1.2…) que HEAD todavía no
     * contiene, o null si ya lo tiene. Los tags que se mueven ("stable",
     * "nightly") no cuentan.
     *
     * @return array{commits: ?int, tag: ?string} commits es null si no hay origin/HEAD
     */
    public function behind(string $path): array
    {
        $ref = 'refs/remotes/origin/HEAD';
        $commits = null;

        $verify = $this->processIn($path, ['rev-parse', '--verify', '--quiet', $ref]);
        $verify->run();
        if ($verify->isSuccessful()) {
            $count = $this->processIn($path, ['rev-list', '--count', "HEAD..{$ref}"]);
            $count->run();
            $commits = $count->isSuccessful() ? (int) trim($count->getOutput()) : null;
        }

        $tags = $this->processIn($path, ['tag', '--list', '--sort=-v:refname']);
        $tags->run();

        $latest = null;
        foreach (preg_split('/\R/', trim($tags->getOutput()), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
            if (preg_match('/^v?\d+(\.\d+)+$/', $tag) === 1) {
                $latest = $tag;
                break;
            }
        }

        if ($latest !== null) {
            // exit 0: HEAD ya contiene ese tag
            $contained = $this->processIn($path, ['merge-base', '--is-ancestor', "refs/tags/{$latest}", 'HEAD']);
            $contained->run();
            if ($contained->getExitCode() === 0) {
                $latest = null;
            }
        }

        return ['commits' => $commits, 'tag' => $latest];
    }

    /** Proceso (sin iniciar) que lista los cambios locales del clon en $path. */
    public function dirtyProcess(string $path): Process
    {
        return $this->processIn($path, ['status', '--porcelain', '--untracked-files=no']);
    }

    /** Ruta absoluta de .git/modules (donde viven los gitdir de los submódulos). */
    public function modulesDir(): string
    {
        return rtrim($this->moduleGitDir(''), '/');
    }

    /** Valor de submodule.fetchJobs, o null si no está definido (o es 0). */
    public function fetchJobs(): ?int
    {
        $value = trim($this->git(['config', '--get', 'submodule.fetchJobs'], [0, 1]));

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Ruta absoluta donde git guarda el gitdir de un submódulo (.git/modules/<nombre>).
     * Si ya existe, quedaron restos de un submódulo anterior con el mismo nombre.
     */
    public function moduleGitDir(string $name): string
    {
        $path = trim($this->git(['rev-parse', '--git-path', "modules/{$name}"]));

        return str_starts_with($path, '/') ? $path : $this->absolute($path);
    }

    /**
     * Proceso (sin iniciar) que clona $url en $path. Corre en paralelo con otros.
     */
    public function cloneProcess(string $url, string $path): Process
    {
        return new Process(
            ['git', 'clone', '--quiet', '--', $url, $path],
            $this->root,
            // Sin esto, un repo privado o inexistente deja a git esperando usuario/clave.
            ['GIT_TERMINAL_PROMPT' => '0'],
            timeout: null,
        );
    }

    /**
     * Registra como submódulo un repo que ya fue clonado en $path.
     * Escribe .gitmodules y el índice, por eso NO puede correr en paralelo.
     *
     * @throws GitException
     */
    public function submoduleAdd(string $url, string $path): void
    {
        $this->git(['submodule', 'add', '--', $url, $path]);
    }

    /**
     * Mueve el .git de cada submódulo a .git/modules/<nombre>.
     *
     * @param list<string> $paths
     * @throws GitException
     */
    public function absorbGitDirs(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        $this->git(['submodule', 'absorbgitdirs', '--', ...$paths]);
    }

    /**
     * git dentro del clon de un plugin. Ojo: si $path no tiene .git propio, git
     * subiría al superproyecto; quien llama debe comprobarlo antes.
     *
     * @param list<string> $args
     */
    private function processIn(string $path, array $args): Process
    {
        return new Process(['git', ...$args], $this->absolute($path), ['GIT_TERMINAL_PROMPT' => '0']);
    }

    /**
     * @param list<string> $args
     * @param list<int> $okCodes
     * @throws GitException
     */
    private function git(array $args, array $okCodes = [0]): string
    {
        $process = new Process(['git', ...$args], $this->root, ['GIT_TERMINAL_PROMPT' => '0']);
        $process->run();

        if (!in_array($process->getExitCode(), $okCodes, true)) {
            $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());
            throw new GitException('git ' . implode(' ', $args) . ' falló: ' . $error);
        }

        return $process->getOutput();
    }
}
