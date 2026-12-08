<?php

declare(strict_types=1);

namespace Stix\Ai;

use Stix\Inspect\PluginDetails;
use Stix\Inspect\Usage;
use Stix\Plugin\InstalledPlugin;

/**
 * Todo lo que se le muestra al modelo para explicar un plugin.
 */
final readonly class ExplainRequest
{
    /**
     * @param array<string, array{content: string, active: bool}> $configFiles
     *        archivos de tu config que lo referencian (ruta relativa => contenido)
     */
    public function __construct(
        public InstalledPlugin $plugin,
        public PluginDetails $details,
        public Usage $usage,
        public ?string $readme = null,
        public array $configFiles = [],
    ) {
    }
}
