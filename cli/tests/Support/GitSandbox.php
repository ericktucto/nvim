<?php

declare(strict_types=1);

namespace Stix\Tests\Support;

use Stix\Support\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Un "repo de nvim" desechable para tests Feature:
 *
 *   <tmp>/nvim/              superproyecto con un commit inicial
 *   <tmp>/fixtures/<name>/   repos con un README.md, para usar como plugins (file://)
 *
 * Mientras existe, los git que se lancen (incluidos los del comando bajo
 * prueba) ignoran tu config global y del sistema.
 */
final class GitSandbox
{
    public const array ENV = [
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_AUTHOR_NAME' => 'stix-test',
        'GIT_AUTHOR_EMAIL' => 'stix@example.invalid',
        'GIT_COMMITTER_NAME' => 'stix-test',
        'GIT_COMMITTER_EMAIL' => 'stix@example.invalid',
    ];

    /** @var array<string, string|false> */
    private array $previousEnv = [];

    private function __construct(
        public readonly string $tmp,
        public readonly string $root,
    ) {
    }

    /**
     * @param list<string> $fixtures repos fixture a crear
     */
    public static function create(array $fixtures = ['plugin-a', 'plugin-b', 'plugin-c']): self
    {
        $tmp = sys_get_temp_dir() . '/stix-test-' . bin2hex(random_bytes(4));
        $sandbox = new self($tmp, "{$tmp}/nvim");
        $sandbox->isolateGit();

        mkdir($sandbox->root, recursive: true);
        $sandbox->git('init', '-q', '-b', 'main');
        file_put_contents("{$sandbox->root}/init.lua", "-- test\n");
        $sandbox->git('add', 'init.lua');
        $sandbox->git('commit', '-q', '-m', 'init');

        foreach ($fixtures as $name) {
            $sandbox->fixture($name);
        }

        return $sandbox;
    }

    public function destroy(): void
    {
        Filesystem::remove($this->tmp);

        foreach ($this->previousEnv as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }

        $this->previousEnv = [];
    }

    /**
     * Crea un repo fixture con un commit y devuelve su ruta.
     *
     * @param array<string, string> $files ruta relativa => contenido (por defecto, un README.md)
     */
    public function fixture(string $name, array $files = []): string
    {
        $dir = "{$this->tmp}/fixtures/{$name}";
        mkdir($dir, recursive: true);
        $this->gitIn($dir, 'init', '-q', '-b', 'main');
        self::write($dir, $files + ['README.md' => "# {$name}\n"]);
        $this->gitIn($dir, 'add', '-A');
        $this->gitIn($dir, 'commit', '-q', '-m', 'init');

        return $dir;
    }

    /**
     * Agrega un commit (y opcionalmente un tag) a un repo fixture.
     *
     * @param array<string, string> $files
     */
    public function commitFixture(string $fixture, array $files, ?string $tag = null): void
    {
        $dir = "{$this->tmp}/fixtures/{$fixture}";
        self::write($dir, $files);
        $this->gitIn($dir, 'add', '-A');
        $this->gitIn($dir, 'commit', '-q', '-m', 'update');

        if ($tag !== null) {
            $this->gitIn($dir, 'tag', $tag);
        }
    }

    /**
     * Instala un fixture en pack/<categoria>/<carga>/<nombre>: como submódulo
     * (igual que stix add) o como clon suelto sin registrar.
     */
    public function install(string $category, string $fixture, bool $registered = true, string $loading = 'start', ?string $name = null): string
    {
        $path = sprintf('pack/%s/%s/%s', $category, $loading, $name ?? $fixture);
        $this->git('clone', '-q', '--', $this->url($fixture), $path);

        if ($registered) {
            $this->git('submodule', 'add', '-q', '--', $this->url($fixture), $path);
            $this->git('submodule', 'absorbgitdirs', '--', $path);
        }

        return $path;
    }

    /**
     * Escribe archivos en el superproyecto (la "config de nvim").
     *
     * @param array<string, string> $files ruta relativa => contenido
     */
    public function writeConfig(array $files): void
    {
        self::write($this->root, $files);
    }

    /**
     * @param array<string, string> $files
     */
    private static function write(string $base, array $files): void
    {
        foreach ($files as $relative => $content) {
            $path = "{$base}/{$relative}";
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), recursive: true);
            }
            file_put_contents($path, $content);
        }
    }

    public function url(string $fixture): string
    {
        return "file://{$this->tmp}/fixtures/{$fixture}";
    }

    /** Ruta absoluta dentro del superproyecto. */
    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->root : "{$this->root}/{$relative}";
    }

    /** git en el superproyecto. */
    public function git(string ...$args): string
    {
        return $this->gitIn($this->root, ...$args);
    }

    public function gitIn(string $cwd, string ...$args): string
    {
        $process = new Process(['git', ...$args], $cwd, self::ENV);
        $process->mustRun();

        return $process->getOutput();
    }

    private function isolateGit(): void
    {
        foreach (self::ENV as $key => $value) {
            $this->previousEnv[$key] = getenv($key);
            putenv("{$key}={$value}");
        }
    }
}
