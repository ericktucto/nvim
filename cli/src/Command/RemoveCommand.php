<?php

declare(strict_types=1);

namespace Stix\Command;

use Stix\Command\Concerns\ResolvesRoot;
use Stix\Git\GitException;
use Stix\Git\Repository;
use Stix\Inspect\Analysis;
use Stix\Inspect\Reference;
use Stix\Inventory\Inventory;
use Stix\Inventory\PluginNotFoundException;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Stix\Support\Filesystem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Quita plugins sin dejar restos: el submódulo (índice, carpeta y .gitmodules),
 * su sección en .git/config, su gitdir en .git/modules y las carpetas que
 * quedan vacías. Antes avisa si tu config todavía lo usa, y no borra cambios
 * locales sin --force.
 */
#[AsCommand(name: 'remove', description: 'Quita plugins: el submódulo, su carpeta y sus restos en .git/modules', aliases: ['rm'])]
final class RemoveCommand extends Command
{
    use ResolvesRoot;

    public function __construct(private readonly string $defaultRoot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'plugins',
                InputArgument::REQUIRED | InputArgument::IS_ARRAY,
                'Nombre del plugin o categoria/nombre (uno o varios)',
                null,
                fn (): array => $this->pluginNames(),
            )
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'No pregunta, y borra aunque se pierdan cambios locales')
            ->addRootOption()
            ->setHelp(<<<'HELP'
                Ejemplos:

                  <info>%command.full_name% windsurf</info>
                  <info>%command.full_name% ai/windsurf core/gitsigns</info>
                  <info>%command.full_name% windsurf --force</info>

                Antes de borrar muestra dónde lo usa tu config y pide confirmación.
                Sin <comment>--force</comment> no borra un plugin con cambios sin commitear, ni un clon
                sin remoto (no se podría volver a clonar).

                Al terminar, revisa los cambios con <comment>git status</comment> y haz commit.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var list<string> $queries */
        $queries = $input->getArgument('plugins');
        $force = (bool) $input->getOption('force');

        $repo = $this->resolveRepository($input, $io);
        if ($repo === null) {
            return self::FAILURE;
        }

        $inventory = new Inventory($repo);
        $plugins = $inventory->scan();

        $targets = $this->resolve($plugins, $queries, $io);
        if ($targets === null) {
            return self::FAILURE;
        }

        $removedIds = array_keys($targets);
        $analysis = Analysis::run($repo->root, $plugins);
        $dirty = $inventory->dirty(array_values($targets));

        $io->newLine();
        $io->writeln(sprintf('Se eliminará(n) <info>%d</info> plugin(s):', count($targets)));
        $io->newLine();

        $blocked = 0;
        foreach ($targets as $id => $plugin) {
            $blockers = self::blockers($plugin, $dirty[$id] ?? 0);
            $blocked += $blockers === [] ? 0 : 1;
            $this->renderPlan($io, $plugin, $blockers, $this->brokenReferences($analysis, $id, $removedIds), $this->dependents($analysis, $id, $removedIds));
        }

        if ($blocked > 0 && !$force) {
            $io->error([
                sprintf('%d plugin(s) tienen algo que se perdería (marcado con ✗).', $blocked),
                'No se borró nada; usa --force para borrarlos igual.',
            ]);

            return self::FAILURE;
        }

        if (!$force) {
            if (!$input->isInteractive()) {
                $io->error('Sin terminal interactiva no puedo preguntar: usa --force.');

                return self::FAILURE;
            }

            if (!$io->confirm(sprintf('¿Eliminar %d plugin(s)?', count($targets)), false)) {
                $io->writeln('Cancelado: no se borró nada.');

                return self::FAILURE;
            }
        }

        /** @var list<Outcome> $outcomes */
        $outcomes = [];
        $broken = [];
        foreach ($targets as $id => $plugin) {
            $outcome = new Outcome($id, $plugin->path());
            $outcomes[] = $outcome;

            try {
                $outcome->succeed($this->removePlugin($repo, $plugin));
                $broken = [...$broken, ...$this->brokenReferences($analysis, $id, $removedIds)];
            } catch (GitException $e) {
                $outcome->fail($e->getMessage());
            }
        }

        return $this->summary($io, $outcomes, array_values(array_unique($broken, SORT_REGULAR)));
    }

    /**
     * Encuentra cada plugin pedido. Si alguno no existe o es ambiguo, no se
     * borra ninguno.
     *
     * @param list<InstalledPlugin> $plugins
     * @param list<string> $queries
     * @return null|array<string, InstalledPlugin> id => plugin, sin repetidos
     */
    private function resolve(array $plugins, array $queries, SymfonyStyle $io): ?array
    {
        $targets = [];
        $errors = [];

        foreach ($queries as $query) {
            try {
                $plugin = Inventory::find($plugins, $query);
                $targets[$plugin->id()] = $plugin;
            } catch (PluginNotFoundException $e) {
                $errors[] = $e->getMessage();
            }
        }

        if ($errors !== []) {
            $io->error([...$errors, 'No se borró nada.']);

            return null;
        }

        return $targets;
    }

    /**
     * Lo que se perdería para siempre al borrar el plugin.
     *
     * @return list<string>
     */
    private static function blockers(InstalledPlugin $plugin, int $dirtyFiles): array
    {
        $blockers = [];

        if ($dirtyFiles > 0) {
            $blockers[] = "{$dirtyFiles} archivo(s) con cambios sin commitear dentro del plugin";
        }

        if ($plugin->status === PluginStatus::Unregistered && $plugin->url === null) {
            $blockers[] = 'es un clon sin remoto: no se podrá volver a clonar';
        }

        return $blockers;
    }

    /**
     * Referencias de tu config que dejan de funcionar: las que solo resuelve
     * algún plugin que se va a quitar.
     *
     * @param list<string> $removedIds
     * @return list<Reference>
     */
    private function brokenReferences(Analysis $analysis, string $id, array $removedIds): array
    {
        $references = array_values(array_filter(
            $analysis->report->referencesTo($id),
            static fn (Reference $ref): bool => array_diff($ref->plugins, $removedIds) === [],
        ));

        usort($references, static fn (Reference $a, Reference $b): int => [!$a->active, $a->file, $a->line] <=> [!$b->active, $b->file, $b->line]);

        return $references;
    }

    /**
     * Plugins que se quedan y lo requieren al cargarse.
     *
     * @param list<string> $removedIds
     * @return list<string>
     */
    private function dependents(Analysis $analysis, string $id, array $removedIds): array
    {
        $usage = $analysis->usages[$id] ?? null;

        return $usage === null ? [] : array_values(array_diff($usage->dependents, $removedIds));
    }

    /**
     * @param list<string> $blockers
     * @param list<Reference> $references
     * @param list<string> $dependents
     */
    private function renderPlan(SymfonyStyle $io, InstalledPlugin $plugin, array $blockers, array $references, array $dependents): void
    {
        $io->writeln(sprintf(
            '  <info>%s</info>  %s  <comment>(%s)</comment>',
            $plugin->id(),
            $plugin->path(),
            $plugin->status === PluginStatus::Unregistered ? 'clon sin registrar' : 'submódulo',
        ));

        foreach ($blockers as $blocker) {
            $io->writeln("     <error>✗</error> {$blocker}");
        }

        if ($references !== []) {
            $io->writeln('     <comment>!</comment> tu config lo usa; esto deja de funcionar:');
            foreach ($references as $ref) {
                $io->writeln('         ' . self::reference($ref));
            }
        }

        if ($dependents !== []) {
            $io->writeln('     <comment>!</comment> lo requieren al cargarse: ' . implode(', ', $dependents));
        }

        $io->newLine();
    }

    /**
     * Borra el plugin y sus restos. Devuelve el detalle para la tabla final.
     *
     * @throws GitException
     */
    private function removePlugin(Repository $repo, InstalledPlugin $plugin): string
    {
        $path = $plugin->path();
        $absolute = $repo->absolute($path);
        $name = $repo->submoduleName($path);

        if ($name !== null) {
            $repo->removeSubmodule($path, $name);
        } elseif ($plugin->registeredSha !== null) {
            $repo->untrack($path);
        }

        // un clon sin registrar no lo borra git; uno registrado ya no está
        Filesystem::remove($absolute);
        Filesystem::removeEmptyParents($absolute, $repo->root);

        // restos del gitdir en .git/modules (los deja `git rm`, y también los
        // de un submódulo anterior en la misma ruta)
        $modules = $repo->modulesDir();
        $gitDir = $repo->moduleGitDir($name ?? $path);
        $cleaned = false;
        if (str_starts_with($gitDir, $modules . '/') && file_exists($gitDir)) {
            Filesystem::remove($gitDir);
            Filesystem::removeEmptyParents($gitDir, $modules);
            $cleaned = true;
        }

        return match (true) {
            $name !== null => 'submódulo quitado' . ($cleaned ? ' (y su gitdir en .git/modules)' : ''),
            $plugin->registeredSha !== null => 'clon borrado y quitado del índice',
            default => 'clon borrado',
        };
    }

    /**
     * @param list<Outcome> $outcomes
     * @param list<Reference> $broken
     */
    private function summary(SymfonyStyle $io, array $outcomes, array $broken): int
    {
        $io->table(
            ['', 'Plugin', 'Ruta', 'Detalle'],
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

        if ($broken !== []) {
            $io->section('Referencias que quedan en tu config');
            foreach ($broken as $ref) {
                $io->writeln(' ' . ($ref->active ? '<error>✗</error>' : '<comment>i</comment>') . ' ' . self::reference($ref));
            }
            $io->writeln('   <comment>→ quítalas: las marcadas con ✗ fallan al cargar Neovim</comment>');
            $io->newLine();
        }

        $ok = count(array_filter($outcomes, static fn (Outcome $outcome): bool => $outcome->ok === true));
        $failed = count($outcomes) - $ok;

        if ($ok > 0) {
            $io->success(sprintf('%d plugin(s) eliminado(s). Revisa con `git status` y haz commit.', $ok));
        }

        if ($failed > 0) {
            $io->error(sprintf('%d plugin(s) no se pudieron eliminar.', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private static function reference(Reference $ref): string
    {
        return sprintf(
            '%s  %s%s',
            $ref->location(),
            $ref->describe(),
            $ref->active ? '' : '  <comment>(no se carga)</comment>',
        );
    }
}
