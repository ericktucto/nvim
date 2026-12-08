<?php

declare(strict_types=1);

namespace Stix\Command;

use Stix\Command\Concerns\ResolvesRoot;
use Stix\Concurrency\ProcessPool;
use Stix\Git\GitException;
use Stix\Git\Repository;
use Stix\Plugin\InvalidSpecException;
use Stix\Plugin\PluginSpec;
use Stix\Plugin\SpecParser;
use Stix\Support\Filesystem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Agrega extensiones como git submodules en dos fases:
 *   1. git clone en paralelo (lo lento: red), con un máximo de --jobs a la vez.
 *   2. git submodule add en serie sobre cada clon (rápido; escribe .gitmodules
 *      y .git/index, así que no puede ir en paralelo), y al final
 *      git submodule absorbgitdirs para dejar cada .git en .git/modules/.
 */
#[AsCommand(name: 'add', description: 'Agrega extensiones como git submodules (clona en paralelo)')]
final class AddCommand extends Command implements SignalableCommandInterface
{
    use ResolvesRoot;

    private const int DEFAULT_JOBS = 4;

    private ?SymfonyStyle $io = null;

    private ?ProcessPool $pool = null;

    private ?Repository $repository = null;

    /**
     * Clones en curso o terminados que todavía no se registraron como submódulo.
     * Si llega Ctrl+C, se borran.
     *
     * @var array<int, PluginSpec>
     */
    private array $pending = [];

    public function __construct(
        private readonly string $defaultRoot,
        private readonly SpecParser $parser = new SpecParser(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'repos',
                InputArgument::REQUIRED | InputArgument::IS_ARRAY,
                'user/repo o URL https de github/gitlab (uno o varios)',
            )
            ->addOption(
                'category',
                'c',
                InputOption::VALUE_REQUIRED,
                'Categoría: se instala en pack/<categoria>/start/<nombre>',
                null,
                fn (): array => $this->categories(),
            )
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Nombre de la carpeta (solo con un repo)')
            ->addJobsOption('Clones en paralelo (por defecto: git config submodule.fetchJobs, o ' . self::DEFAULT_JOBS . ')')
            ->addRootOption()
            ->setHelp(<<<'HELP'
                Ejemplos:

                  <info>%command.full_name% folke/flash.nvim --category=core</info>
                  <info>%command.full_name% folke/flash.nvim nvim-lua/plenary.nvim -c common -j 8</info>
                  <info>%command.full_name% https://gitlab.com/gabmus/vim-blueprint -c language-support --name=blueprint</info>

                Al terminar, revisa los cambios con <comment>git status</comment> y haz commit.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = $io = new SymfonyStyle($input, $output);

        /** @var list<string> $repos */
        $repos = $input->getArgument('repos');
        $category = $input->getOption('category');
        $name = $input->getOption('name');

        if (!is_string($category) || $category === '') {
            $io->error('Falta --category (por ejemplo: --category=core).');

            return self::INVALID;
        }

        if ($name !== null && count($repos) > 1) {
            $io->error('--name solo se puede usar con un único repo.');

            return self::INVALID;
        }

        $jobs = $this->jobsOption($input, $io);
        if ($jobs === false) {
            return self::INVALID;
        }

        $this->repository = $repo = $this->resolveRepository($input, $io);
        if ($repo === null) {
            return self::FAILURE;
        }

        /** @var array<int, Outcome> $outcomes una fila por repo, en el orden en que se pasaron */
        $outcomes = [];
        $specs = $this->collect($repos, $category, is_string($name) ? $name : null, $repo, $outcomes);

        if ($specs !== []) {
            $jobs = min($jobs ?? $repo->fetchJobs() ?? self::DEFAULT_JOBS, count($specs));
            $cloned = $this->cloneAll($specs, $jobs, $repo, $io, $outcomes);
            $this->registerAll($cloned, $repo, $io, $outcomes);
        }

        return $this->summary($io, $outcomes);
    }

    /**
     * Interpreta y valida cada repo antes de clonar nada.
     *
     * @param list<string> $repos
     * @param array<int, Outcome> $outcomes se llena con una fila por repo
     * @param-out array<int, Outcome> $outcomes
     * @return array<int, PluginSpec> solo los válidos, indexados por su posición en $repos
     */
    private function collect(array $repos, string $category, ?string $name, Repository $repo, array &$outcomes): array
    {
        $registered = array_map(SpecParser::normalizeUrl(...), $repo->submoduleUrls());
        $seenPaths = [];
        $seenUrls = [];
        $specs = [];

        foreach ($repos as $i => $raw) {
            try {
                $spec = $this->parser->parse($raw, $category, $name);
            } catch (InvalidSpecException $e) {
                $outcomes[$i] = new Outcome($raw);
                $outcomes[$i]->fail($e->getMessage());
                continue;
            }

            $url = SpecParser::normalizeUrl($spec->url);
            $absolute = $repo->absolute($spec->path());

            $error = match (true) {
                isset($seenPaths[$spec->path()]), isset($seenUrls[$url]) => 'repetido en los argumentos',
                in_array($url, $registered, true) => 'ya está registrado en .gitmodules',
                file_exists($absolute) || is_link($absolute) => 'la carpeta ya existe',
                file_exists($gitDir = $repo->moduleGitDir($spec->path()))
                    => "quedan restos de un submódulo anterior en {$gitDir}; bórralos primero",
                default => null,
            };

            $seenPaths[$spec->path()] = true;
            $seenUrls[$url] = true;
            $outcomes[$i] = new Outcome($spec->id(), $spec->path());

            if ($error !== null) {
                $outcomes[$i]->fail($error);
                continue;
            }

            $specs[$i] = $spec;
        }

        return $specs;
    }

    /**
     * Fase 1: git clone en paralelo.
     *
     * @param array<int, PluginSpec> $specs
     * @param array<int, Outcome> $outcomes
     * @return array<int, PluginSpec> los que se clonaron bien
     */
    private function cloneAll(array $specs, int $jobs, Repository $repo, SymfonyStyle $io, array $outcomes): array
    {
        $total = count($specs);
        $io->writeln(sprintf('Clonando <info>%d</info> extensión(es) con <info>%d</info> job(s)…', $total, $jobs));

        $this->pool = new ProcessPool($jobs);
        foreach ($specs as $i => $spec) {
            $this->pool->add((string) $i, $repo->cloneProcess($spec->url, $spec->path()));
            $this->pending[$i] = $spec;
        }

        $cloned = [];
        $done = 0;

        $this->pool->run(function (string $key, Process $process, ?\Throwable $error) use (
            $specs,
            $total,
            $io,
            $outcomes,
            &$cloned,
            &$done,
        ): void {
            $i = (int) $key;
            $spec = $specs[$i];
            $progress = sprintf('  [%d/%d]', ++$done, $total);

            if ($error === null && $process->isSuccessful()) {
                $cloned[$i] = $spec;
                $io->writeln("{$progress} <info>clonado</info> {$spec->id()}");

                return;
            }

            $reason = $error?->getMessage() ?? self::cloneError($process);
            unset($this->pending[$i]);
            $this->discard($spec);
            $outcomes[$i]->fail("git clone falló: {$reason}");
            $io->writeln("{$progress} <error>falló</error> {$spec->id()}: {$reason}");
        });

        $this->pool = null;
        ksort($cloned);

        return $cloned;
    }

    /**
     * Fase 2: registrar cada clon como submódulo, uno por uno.
     *
     * @param array<int, PluginSpec> $cloned
     * @param array<int, Outcome> $outcomes
     */
    private function registerAll(array $cloned, Repository $repo, SymfonyStyle $io, array $outcomes): void
    {
        $added = [];

        foreach ($cloned as $i => $spec) {
            // Si llega Ctrl+C a mitad de un `submodule add`, mejor dejar la carpeta
            // que borrarla con el índice a medio escribir.
            unset($this->pending[$i]);

            try {
                $repo->submoduleAdd($spec->url, $spec->path());
                $added[] = $spec->path();
                $outcomes[$i]->succeed($spec->url);
            } catch (GitException $e) {
                $this->discard($spec);
                $outcomes[$i]->fail($e->getMessage());
            }
        }

        try {
            $repo->absorbGitDirs($added);
        } catch (GitException $e) {
            $io->warning([
                'Los submódulos se agregaron, pero su .git no se pudo mover a .git/modules:',
                $e->getMessage(),
                'Ejecuta: git submodule absorbgitdirs',
            ]);
        }
    }

    /**
     * @param array<int, Outcome> $outcomes
     */
    private function summary(SymfonyStyle $io, array $outcomes): int
    {
        ksort($outcomes);

        $io->newLine();
        $io->table(
            ['', 'Extensión', 'Ruta', 'Detalle'],
            array_map(
                static fn (Outcome $outcome): array => [
                    $outcome->ok === true ? '<info>✓</info>' : '<error>✗</error>',
                    $outcome->label,
                    $outcome->path,
                    $outcome->message,
                ],
                $outcomes,
            ),
        );

        $ok = count(array_filter($outcomes, static fn (Outcome $outcome): bool => $outcome->ok === true));
        $failed = count($outcomes) - $ok;

        if ($ok > 0) {
            $io->success(sprintf(
                '%d extensión(es) agregada(s). Revisa con `git status` y haz commit.',
                $ok,
            ));
        }

        if ($failed > 0) {
            $io->error(sprintf('%d extensión(es) no se pudieron agregar.', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int
    {
        $this->pool?->stop();

        if ($this->pending !== []) {
            $this->io?->warning(sprintf('Cancelado: limpiando %d clon(es) sin registrar…', count($this->pending)));

            foreach ($this->pending as $spec) {
                $this->discard($spec);
            }

            $this->pending = [];
        }

        return 128 + $signal;
    }

    /** Borra la carpeta de un clon fallido o cancelado, y sus padres si quedaron vacíos. */
    private function discard(PluginSpec $spec): void
    {
        if ($this->repository === null) {
            return;
        }

        $absolute = $this->repository->absolute($spec->path());
        Filesystem::remove($absolute);
        Filesystem::removeEmptyParents($absolute, $this->repository->root);
    }

    private static function cloneError(Process $process): string
    {
        $lines = preg_split('/\R/', trim($process->getErrorOutput()), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $last = $lines === [] ? 'código de salida ' . $process->getExitCode() : end($lines);

        // git pide usuario/clave cuando el repo no existe o es privado
        if (str_contains($last, 'terminal prompts disabled')) {
            return 'el repo no existe o es privado';
        }

        return $last;
    }
}
