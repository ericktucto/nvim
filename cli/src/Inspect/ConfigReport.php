<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Resultado de analizar tu config: qué archivos se cargan y qué referencias
 * hay a plugins.
 */
final readonly class ConfigReport
{
    /**
     * @param array<string, bool> $files archivo relativo => se carga
     * @param list<Reference> $references referencias a plugins instalados
     * @param list<Reference> $missing require de módulos que nadie define
     */
    public function __construct(
        public array $files,
        public array $references,
        public array $missing,
    ) {
    }

    /**
     * @return list<Reference>
     */
    public function referencesTo(string $pluginId): array
    {
        return array_values(array_filter(
            $this->references,
            static fn (Reference $ref): bool => in_array($pluginId, $ref->plugins, true),
        ));
    }

    public function isActive(string $file): bool
    {
        return $this->files[$file] ?? false;
    }
}
