<?php

declare(strict_types=1);

namespace Stix\Plugin;

/**
 * Una extensión a instalar en pack/<category>/start/<name>.
 */
final readonly class PluginSpec
{
    public function __construct(
        public string $url,
        public string $category,
        public string $name,
    ) {
    }

    /** Ruta relativa a la raíz del repo de nvim. */
    public function path(): string
    {
        return "pack/{$this->category}/start/{$this->name}";
    }

    /** Identificador corto para mostrar: <category>/<name>. */
    public function id(): string
    {
        return "{$this->category}/{$this->name}";
    }
}
