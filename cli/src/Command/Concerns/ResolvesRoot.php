<?php

declare(strict_types=1);

namespace Stix\Command\Concerns;

use Stix\Git\GitException;
use Stix\Git\Repository;
use Stix\Inventory\Inventory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Opciones y ayudas comunes a los comandos que trabajan sobre el repo de nvim.
 * La clase que lo usa debe tener la propiedad `string $defaultRoot`.
 */
trait ResolvesRoot
{
    protected function addRootOption(): static
    {
        return $this->addOption('root', null, InputOption::VALUE_REQUIRED, 'Raíz del repo de nvim (por defecto: este repo)');
    }

    protected function addJobsOption(string $description): static
    {
        return $this->addOption('jobs', 'j', InputOption::VALUE_REQUIRED, $description);
    }

    /** El repo de --root (o el de stix). Si no es un repo git, muestra el error y devuelve null. */
    protected function resolveRepository(InputInterface $input, SymfonyStyle $io): ?Repository
    {
        $root = $input->getOption('root');

        try {
            return Repository::discover(is_string($root) ? $root : $this->defaultRoot);
        } catch (GitException $e) {
            $io->error($e->getMessage());

            return null;
        }
    }

    /**
     * Valor de --jobs: null si no se pasó, false si es inválido (ya mostró el error).
     */
    protected function jobsOption(InputInterface $input, SymfonyStyle $io): int|false|null
    {
        $jobs = $input->getOption('jobs');
        if ($jobs === null) {
            return null;
        }

        if (!is_string($jobs) || !ctype_digit($jobs) || (int) $jobs < 1) {
            $io->error('--jobs debe ser un entero mayor o igual a 1.');

            return false;
        }

        return (int) $jobs;
    }

    /**
     * Categorías existentes (pack/*), para el autocompletado.
     *
     * @return list<string>
     */
    protected function categories(): array
    {
        return array_map('basename', glob($this->defaultRoot . '/pack/*', GLOB_ONLYDIR) ?: []);
    }

    /**
     * Nombres e ids de los plugins instalados, para el autocompletado.
     *
     * @return list<string>
     */
    protected function pluginNames(): array
    {
        return Inventory::names($this->defaultRoot);
    }
}
