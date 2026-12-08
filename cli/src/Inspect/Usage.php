<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Cómo se usa un plugin.
 */
final readonly class Usage
{
    /**
     * @param list<Reference> $references en tu config (activas e inactivas)
     * @param list<string> $dependents ids de plugins en uso que lo requieren al cargarse
     * @param list<string> $optionalDependents ids de plugins en uso que lo requieren de forma opcional
     */
    public function __construct(
        public UsageKind $kind,
        public array $references = [],
        public array $dependents = [],
        public array $optionalDependents = [],
    ) {
    }

    /**
     * @return list<Reference>
     */
    public function activeReferences(): array
    {
        return array_values(array_filter($this->references, static fn (Reference $ref): bool => $ref->active));
    }
}
