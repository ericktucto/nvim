<?php

declare(strict_types=1);

namespace Stix\Command;

use Stix\Command\Concerns\ResolvesRoot;
use Stix\Inspect\PluginInspector;
use Stix\Inspect\ReadmeSummary;
use Stix\Inventory\Inventory;
use Stix\Inventory\UpdateChecker;
use Stix\Inventory\UpdateStatus;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Terminal;

/**
 * Lista los plugins instalados en pack/, agrupados por categoría.
 */
#[AsCommand(name: 'plugins', description: 'Lista los plugins instalados (versión, estado y descripción)')]
final class PluginsCommand extends Command implements SignalableCommandInterface
{
    use ResolvesRoot;

    private const int DEFAULT_JOBS = 8;

    private ?UpdateChecker $checker = null;

    public function __construct(private readonly string $defaultRoot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'category',
                'c',
                InputOption::VALUE_REQUIRED,
                'Solo los plugins de esta categoría',
                null,
                fn (): array => $this->categories(),
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Salida en JSON (para scripts)')
            ->addOption('outdated', null, InputOption::VALUE_NONE, 'Busca actualizaciones con git fetch en paralelo (usa red; no actualiza nada)')
            ->addJobsOption('Fetch en paralelo con --outdated (por defecto: git config submodule.fetchJobs, o ' . self::DEFAULT_JOBS . ')')
            ->addRootOption()
            ->setHelp(<<<'HELP'
                Ejemplos:

                  <info>%command.full_name%</info>
                  <info>%command.full_name% -c core</info>
                  <info>%command.full_name% --outdated -j 8</info>
                  <info>%command.full_name% --json</info>

                Para ver el detalle de uno: <comment>php stix show <nombre></comment>.
                Para buscar problemas: <comment>php stix doctor</comment>.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $json = (bool) $input->getOption('json');
        $outdated = (bool) $input->getOption('outdated');
        $category = $input->getOption('category');

        $jobs = $this->jobsOption($input, $io);
        if ($jobs === false) {
            return self::INVALID;
        }

        $repo = $this->resolveRepository($input, $io);
        if ($repo === null) {
            return self::FAILURE;
        }

        $plugins = (new Inventory($repo))->scan();

        if (is_string($category) && $category !== '') {
            $categories = array_values(array_unique(array_map(static fn (InstalledPlugin $p): string => $p->category, $plugins)));
            if (!in_array($category, $categories, true)) {
                $io->error(sprintf('No hay plugins en la categoría "%s". Categorías: %s', $category, implode(', ', $categories)));

                return self::INVALID;
            }

            $plugins = array_values(array_filter($plugins, static fn (InstalledPlugin $p): bool => $p->category === $category));
        }

        $descriptions = [];
        foreach ($plugins as $plugin) {
            $descriptions[$plugin->id()] = PluginInspector::inspect($repo->absolute($plugin->path()))->description;
        }

        $updates = [];
        if ($outdated) {
            $this->checker = new UpdateChecker($repo);
            $total = count(array_filter($plugins, static fn (InstalledPlugin $p): bool => $p->status->hasCheckout()));
            $jobs ??= $repo->fetchJobs() ?? self::DEFAULT_JOBS;

            if (!$json) {
                $io->writeln(sprintf('Buscando actualizaciones de <info>%d</info> plugin(s) con <info>%d</info> job(s)…', $total, min($jobs, max(1, $total))));
            }

            $done = 0;
            $updates = $this->checker->check($plugins, $jobs, static function (InstalledPlugin $plugin, ?string $error) use ($io, $json, $total, &$done): void {
                if ($json) {
                    return;
                }

                $progress = sprintf('  [%d/%d]', ++$done, $total);
                $io->writeln($error === null
                    ? "{$progress} <info>ok</info> {$plugin->id()}"
                    : "{$progress} <error>falló</error> {$plugin->id()}: {$error}");
            });
            $this->checker = null;
        }

        if ($json) {
            $output->writeln((string) json_encode(
                array_map(fn (InstalledPlugin $p): array => $this->toArray($p, $descriptions[$p->id()], $updates[$p->id()] ?? null, $outdated), $plugins),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        } else {
            $this->render($io, $output, $plugins, $descriptions, $updates, $outdated);
        }

        $failed = array_filter($updates, static fn (UpdateStatus $u): bool => $u->error !== null);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param list<InstalledPlugin> $plugins
     * @param array<string, ?string> $descriptions
     * @param array<string, UpdateStatus> $updates
     */
    private function render(SymfonyStyle $io, OutputInterface $output, array $plugins, array $descriptions, array $updates, bool $outdated): void
    {
        if ($plugins === []) {
            $io->writeln('No hay plugins en pack/.');

            return;
        }

        $byCategory = [];
        foreach ($plugins as $plugin) {
            $byCategory[$plugin->category][] = $plugin;
        }

        $descriptionWidth = $this->descriptionWidth($plugins, $updates, $outdated);

        foreach ($byCategory as $category => $group) {
            $io->section(sprintf('%s (%d)', $category, count($group)));

            $headers = ['Nombre', 'Versión', 'Fecha', 'Estado'];
            if ($outdated) {
                $headers[] = 'Actualizaciones';
            }
            $headers[] = 'Descripción';

            $rows = [];
            foreach ($group as $plugin) {
                $row = [$plugin->name, $plugin->version() ?? '-', $plugin->date ?? '-', self::status($plugin->status)];
                if ($outdated) {
                    $row[] = self::update($updates[$plugin->id()] ?? null);
                }
                $description = $descriptions[$plugin->id()] ?? null;
                $row[] = $description !== null ? ReadmeSummary::truncate($description, $descriptionWidth) : '<comment>sin descripción</comment>';
                $rows[] = $row;
            }

            $io->createTable()->setStyle('compact')->setHeaders($headers)->setRows($rows)->render();
            $io->newLine();
        }

        $io->writeln($this->summary($plugins, $updates, $outdated));
    }

    /**
     * @param list<InstalledPlugin> $plugins
     * @param array<string, UpdateStatus> $updates
     */
    private function summary(array $plugins, array $updates, bool $outdated): string
    {
        $counts = [];
        foreach ($plugins as $plugin) {
            $counts[$plugin->status->value] = ($counts[$plugin->status->value] ?? 0) + 1;
        }

        $parts = [];
        $registered = count($plugins) - ($counts[PluginStatus::Unregistered->value] ?? 0);
        $parts[] = "{$registered} submódulo(s)";
        foreach ([PluginStatus::Unregistered, PluginStatus::Modified, PluginStatus::Uninitialized, PluginStatus::Missing] as $status) {
            if (($counts[$status->value] ?? 0) > 0) {
                $parts[] = sprintf('%d %s', $counts[$status->value], $status->label());
            }
        }

        $text = sprintf('<info>%d plugin(s)</info>: %s.', count($plugins), implode(', ', $parts));

        if ($outdated) {
            $behind = count(array_filter($updates, static fn (UpdateStatus $u): bool => $u->hasUpdates()));
            $errors = count(array_filter($updates, static fn (UpdateStatus $u): bool => $u->error !== null));
            $text .= sprintf(' %d con actualizaciones', $behind) . ($errors > 0 ? ", <error>{$errors} con error</error>" : '') . '.';
        }

        return $text;
    }

    /**
     * Ancho para la descripción: lo que sobra de la terminal tras las otras columnas.
     *
     * @param list<InstalledPlugin> $plugins
     * @param array<string, UpdateStatus> $updates
     */
    private function descriptionWidth(array $plugins, array $updates, bool $outdated): int
    {
        $widths = [6, 7, 10, 6]; // mínimos: encabezados
        foreach ($plugins as $plugin) {
            $widths[0] = max($widths[0], mb_strlen($plugin->name));
            $widths[1] = max($widths[1], mb_strlen($plugin->version() ?? '-'));
            $widths[3] = max($widths[3], mb_strlen($plugin->status->label()));
            if ($outdated) {
                $widths[4] = max($widths[4] ?? 15, mb_strlen(($updates[$plugin->id()] ?? new UpdateStatus())->describe()));
            }
        }

        $used = array_sum($widths) + count($widths) * 3;

        return max(30, (new Terminal())->getWidth() - $used - 2);
    }

    private static function status(PluginStatus $status): string
    {
        return match ($status) {
            PluginStatus::Ok => '<info>ok</info>',
            PluginStatus::Modified => "<comment>{$status->label()}</comment>",
            default => "<error>{$status->label()}</error>",
        };
    }

    private static function update(?UpdateStatus $update): string
    {
        if ($update === null) {
            return '-';
        }

        return match (true) {
            $update->error !== null => "<error>{$update->describe()}</error>",
            $update->isUpToDate() => '<info>al día</info>',
            default => "<comment>{$update->describe()}</comment>",
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(InstalledPlugin $plugin, ?string $description, ?UpdateStatus $update, bool $outdated): array
    {
        $data = [
            'id' => $plugin->id(),
            'category' => $plugin->category,
            'name' => $plugin->name,
            'path' => $plugin->path(),
            'loading' => $plugin->loading,
            'url' => $plugin->url,
            'status' => $plugin->status->value,
            'version' => $plugin->version(),
            'commit' => $plugin->head,
            'date' => $plugin->date,
            'description' => $description,
        ];

        if ($outdated) {
            $data['updates'] = $update === null ? null : [
                'behind' => $update->behind,
                'latest_tag' => $update->latestTag,
                'error' => $update->error,
            ];
        }

        return $data;
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int
    {
        $this->checker?->stop();

        return 128 + $signal;
    }
}
