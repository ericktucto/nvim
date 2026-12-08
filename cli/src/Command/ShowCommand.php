<?php

declare(strict_types=1);

namespace Stix\Command;

use Stix\Ai\CachingExplainer;
use Stix\Ai\Explainer;
use Stix\Ai\ExplainerException;
use Stix\Ai\ExplainRequest;
use Stix\Command\Concerns\ResolvesRoot;
use Stix\Git\Repository;
use Stix\Inspect\Analysis;
use Stix\Inspect\PluginDetails;
use Stix\Inspect\Reference;
use Stix\Inspect\Usage;
use Stix\Inspect\UsageKind;
use Stix\Inventory\Inventory;
use Stix\Inventory\PluginNotFoundException;
use Stix\Plugin\InstalledPlugin;
use Stix\Plugin\PluginStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Explica un plugin: qué es, qué trae y dónde lo usas. Con --ai, además le
 * pide a Claude Haiku una explicación en español.
 */
#[AsCommand(name: 'show', description: 'Explica un plugin instalado: qué hace, qué trae y dónde lo usas')]
final class ShowCommand extends Command
{
    use ResolvesRoot;

    private const int MAX_LISTED = 8;

    /**
     * @param null|\Closure(bool): Explainer $explainerFactory recibe --refresh; null = sin --ai
     */
    public function __construct(
        private readonly string $defaultRoot,
        private readonly ?\Closure $explainerFactory = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'plugin',
                InputArgument::REQUIRED,
                'Nombre del plugin (o categoria/nombre)',
                null,
                fn (): array => $this->pluginNames(),
            )
            ->addOption('ai', null, InputOption::VALUE_NONE, 'Agrega una explicación en español generada por Claude Haiku (usa la API)')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Con --ai: ignora la explicación guardada en caché')
            ->addRootOption()
            ->setHelp(<<<'HELP'
                Ejemplos:

                  <info>%command.full_name% gitsigns</info>
                  <info>%command.full_name% core/gitsigns</info>
                  <info>%command.full_name% gitsigns --ai</info>

                Con <comment>--ai</comment> se llama a la API de Claude (modelo claude-haiku-5-5). Necesita
                credenciales: <comment>ant auth login</comment> o la variable <comment>ANTHROPIC_API_KEY</comment>.
                La respuesta se guarda en ~/.cache/stix/explain y se reusa mientras no
                cambien el README ni tu config; <comment>--refresh</comment> la regenera.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $query = $input->getArgument('plugin');
        $ai = (bool) $input->getOption('ai');
        $factory = $this->explainerFactory;

        if ($ai && $factory === null) {
            $io->error('--ai no está disponible en esta instalación.');

            return self::INVALID;
        }

        $repo = $this->resolveRepository($input, $io);
        if ($repo === null) {
            return self::FAILURE;
        }

        $plugins = (new Inventory($repo))->scan();

        try {
            $plugin = Inventory::find($plugins, is_string($query) ? $query : '');
        } catch (PluginNotFoundException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $analysis = Analysis::run($repo->root, $plugins);
        $details = $analysis->details[$plugin->id()] ?? new PluginDetails();
        $usage = $analysis->usages[$plugin->id()] ?? new Usage(UsageKind::None);

        $this->render($io, $plugin, $details, $usage);

        if (!$ai) {
            return self::SUCCESS;
        }

        return $this->explain(
            $io,
            $output,
            $factory((bool) $input->getOption('refresh')),
            $this->request($repo, $plugin, $details, $usage, $analysis),
        );
    }

    private function render(SymfonyStyle $io, InstalledPlugin $plugin, PluginDetails $details, Usage $usage): void
    {
        $io->newLine();
        $io->writeln(sprintf('<info>%s</info>  <comment>%s</comment>', $plugin->name, $plugin->id()));
        $io->writeln($details->description ?? ($details->readme === null
            ? '<comment>(sin README)</comment>'
            : '<comment>(el README no tiene un párrafo de descripción)</comment>'));
        $io->newLine();

        $rows = [
            ['Repo', $plugin->url ?? '<comment>desconocido</comment>'],
            ['Ruta', $plugin->path() . ($plugin->loading === 'opt' ? '  (opcional: se carga con :packadd)' : '  (se carga al iniciar)')],
            ['Versión', implode(' · ', array_unique(array_filter([$plugin->version(), $plugin->head !== null ? substr($plugin->head, 0, 7) : null, $plugin->date])))],
            ['Estado', self::status($plugin->status)],
            ['Licencia', $details->license ?? '<comment>sin archivo de licencia</comment>'],
            ['Módulos', self::listed(array_map(static fn (string $m): string => "require(\"{$m}\")", $details->modules), 'ninguno')],
            ['Comandos', self::listed(array_map(static fn (string $c): string => ":{$c}", $details->commands), 'ninguno encontrado')],
            ['Ayuda', self::listed(array_map(static fn (string $h): string => ":help {$h}", $details->helpFiles), 'sin doc/')],
        ];

        if ($details->colorschemes !== []) {
            $rows[] = ['Temas', self::listed(array_map(static fn (string $c): string => ":colorscheme {$c}", $details->colorschemes), '')];
        }

        $rows[] = ['Uso', $this->usage($usage)];

        $io->createTable()->setStyle('compact')->setRows($rows)->render();
        $io->newLine();
    }

    private function usage(Usage $usage): string
    {
        $lines = [self::usageLabel($usage->kind)];

        if ($usage->dependents !== []) {
            $lines[] = 'lo requieren: ' . implode(', ', $usage->dependents);
        }
        if ($usage->optionalDependents !== []) {
            $lines[] = 'lo usan de forma opcional: ' . implode(', ', $usage->optionalDependents);
        }

        $references = $usage->references;
        usort($references, static fn (Reference $a, Reference $b): int => [!$a->active, $a->file, $a->line] <=> [!$b->active, $b->file, $b->line]);

        foreach (array_slice($references, 0, self::MAX_LISTED * 2) as $ref) {
            $lines[] = sprintf(
                '%s  %s%s',
                $ref->location(),
                $ref->describe(),
                $ref->active ? '' : '  <comment>(no se carga)</comment>',
            );
        }

        if (count($references) > self::MAX_LISTED * 2) {
            $lines[] = sprintf('… y %d más', count($references) - self::MAX_LISTED * 2);
        }

        return implode("\n", $lines);
    }

    private function request(Repository $repo, InstalledPlugin $plugin, PluginDetails $details, Usage $usage, Analysis $analysis): ExplainRequest
    {
        $configFiles = [];
        foreach ($usage->references as $ref) {
            if (!isset($configFiles[$ref->file])) {
                $configFiles[$ref->file] = [
                    'content' => (string) file_get_contents($repo->absolute($ref->file)),
                    'active' => $analysis->report->isActive($ref->file),
                ];
            }
        }
        ksort($configFiles);

        return new ExplainRequest(
            plugin: $plugin,
            details: $details,
            usage: $usage,
            readme: $details->readme !== null ? (string) file_get_contents($details->readme) : null,
            configFiles: $configFiles,
        );
    }

    private function explain(SymfonyStyle $io, OutputInterface $output, Explainer $explainer, ExplainRequest $request): int
    {
        $io->section("Explicación ({$explainer->model()})");

        try {
            foreach ($explainer->explain($request) as $chunk) {
                $output->write($chunk, false, OutputInterface::OUTPUT_RAW);
            }
        } catch (ExplainerException $e) {
            $io->newLine();
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->newLine(2);
        if ($explainer instanceof CachingExplainer && $explainer->lastWasCached()) {
            $io->writeln('<comment>(desde la caché; --refresh para regenerarla)</comment>');
        }

        return self::SUCCESS;
    }

    private static function usageLabel(UsageKind $kind): string
    {
        return match ($kind) {
            UsageKind::Config, UsageKind::Dependency, UsageKind::Runtime => "<info>{$kind->label()}</info>",
            UsageKind::Optional, UsageKind::Theme => "<comment>{$kind->label()}</comment>",
            default => "<error>{$kind->label()}</error>",
        };
    }

    private static function status(PluginStatus $status): string
    {
        return match ($status) {
            PluginStatus::Ok => '<info>ok</info> (submódulo)',
            PluginStatus::Unregistered => '<error>sin registrar</error> (clon fuera de .gitmodules)',
            PluginStatus::Modified => '<comment>commit distinto</comment> al registrado en el índice',
            default => "<error>{$status->label()}</error>",
        };
    }

    /**
     * @param list<string> $items
     */
    private static function listed(array $items, string $empty): string
    {
        if ($items === []) {
            return "<comment>{$empty}</comment>";
        }

        $shown = array_slice($items, 0, self::MAX_LISTED);
        $text = implode(', ', $shown);

        return count($items) > self::MAX_LISTED
            ? $text . sprintf(' … (+%d)', count($items) - self::MAX_LISTED)
            : $text;
    }
}
