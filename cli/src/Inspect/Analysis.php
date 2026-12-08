<?php

declare(strict_types=1);

namespace Stix\Inspect;

use Stix\Plugin\InstalledPlugin;

/**
 * Junta todo lo que se sabe de los plugins sin usar git: metadatos de cada
 * uno, el análisis de tu config y cómo se usa cada plugin.
 */
final readonly class Analysis
{
    /**
     * @param array<string, PluginDetails> $details id => metadatos
     * @param array<string, Usage> $usages id => uso
     */
    private function __construct(
        public array $details,
        public ConfigReport $report,
        public array $usages,
    ) {
    }

    /**
     * @param list<InstalledPlugin> $plugins
     */
    public static function run(string $root, array $plugins): self
    {
        $dirs = [];
        $details = [];
        foreach ($plugins as $plugin) {
            $details[$plugin->id()] = PluginInspector::inspect("{$root}/{$plugin->path()}");
            if ($plugin->status->hasCheckout()) {
                $dirs[$plugin->id()] = "{$root}/{$plugin->path()}";
            }
        }

        $modules = new ModuleIndex(
            $root,
            $dirs,
            array_map(static fn (PluginDetails $d): array => $d->modules, $details),
        );

        $report = (new ConfigAnalyzer(
            $root,
            $modules,
            array_map(static fn (PluginDetails $d): array => $d->commands, $details),
            array_map(static fn (PluginDetails $d): array => $d->colorschemes, $details),
        ))->analyze();

        $usages = (new UsageResolver($dirs, $details, $modules))->resolve($report);

        return new self($details, $report, $usages);
    }
}
