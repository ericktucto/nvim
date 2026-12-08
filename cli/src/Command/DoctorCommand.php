<?php

declare(strict_types=1);

namespace Stix\Command;

use Stix\Command\Concerns\ResolvesRoot;
use Stix\Doctor\Doctor;
use Stix\Doctor\Finding;
use Stix\Doctor\Level;
use Stix\Inspect\Analysis;
use Stix\Inventory\Inventory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Busca problemas en los plugins y en cómo los usa tu config. Solo lee.
 */
#[AsCommand(name: 'doctor', description: 'Busca problemas: submódulos, plugins sin usar y require de plugins que faltan')]
final class DoctorCommand extends Command
{
    use ResolvesRoot;

    public function __construct(private readonly string $defaultRoot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addRootOption()
            ->setHelp(<<<'HELP'
                Revisa, sin cambiar nada:
                  - submódulos sin registrar, sin inicializar, sin carpeta o en otro commit;
                  - cambios locales dentro de un plugin y restos en .git/modules;
                  - require de módulos que ningún plugin instalado define;
                  - plugins que no usa tu config (siguiendo qué archivos carga Neovim).

                Sale con código 1 si encuentra errores.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $repo = $this->resolveRepository($input, $io);
        if ($repo === null) {
            return self::FAILURE;
        }

        $inventory = new Inventory($repo);
        $plugins = $inventory->scan();
        $analysis = Analysis::run($repo->root, $plugins);

        $findings = Doctor::diagnose(
            plugins: $plugins,
            details: $analysis->details,
            usages: $analysis->usages,
            report: $analysis->report,
            dirty: $inventory->dirty($plugins),
            orphanModules: $inventory->orphanModules(),
            emptyCategories: $inventory->emptyCategories(),
        );

        $counts = [];
        foreach ($findings as $finding) {
            $counts[$finding->level->value] = ($counts[$finding->level->value] ?? 0) + 1;
        }

        foreach ([Level::Error, Level::Warning, Level::Info] as $level) {
            $group = array_filter($findings, static fn (Finding $f): bool => $f->level === $level);
            if ($group === []) {
                continue;
            }

            $io->section(sprintf('%s (%d)', $level->label(), count($group)));
            foreach ($group as $finding) {
                $io->writeln(sprintf(' %s <options=bold>%s</>: %s', self::marker($level), $finding->subject, $finding->message));
                if ($finding->hint !== null) {
                    $io->writeln("     <fg=gray>→ {$finding->hint}</>");
                }
            }
        }

        $io->newLine();
        $summary = sprintf(
            '%d plugin(s) revisados: %d error(es), %d aviso(s), %d nota(s).',
            count($plugins),
            $counts[Level::Error->value] ?? 0,
            $counts[Level::Warning->value] ?? 0,
            $counts[Level::Info->value] ?? 0,
        );

        if (($counts[Level::Error->value] ?? 0) > 0) {
            $io->writeln("<error>{$summary}</error>");

            return self::FAILURE;
        }

        $io->writeln($findings === [] ? "<info>{$summary} Todo en orden.</info>" : "<info>{$summary}</info>");

        return self::SUCCESS;
    }

    private static function marker(Level $level): string
    {
        return match ($level) {
            Level::Error => '<fg=red>✗</>',
            Level::Warning => '<fg=yellow>!</>',
            Level::Info => '<fg=blue>i</>',
        };
    }
}
