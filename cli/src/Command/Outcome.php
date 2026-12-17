<?php

declare(strict_types=1);

namespace Stix\Command;

/**
 * Resultado de un plugin en `stix add` o `stix remove`: una fila de la tabla final.
 */
final class Outcome
{
    /** null = todavía en proceso */
    public ?bool $ok = null;

    public string $message = '';

    public function __construct(
        public readonly string $label,
        public readonly string $path = '',
    ) {
    }

    public function succeed(string $message): void
    {
        $this->ok = true;
        $this->message = $message;
    }

    public function fail(string $message): void
    {
        $this->ok = false;
        $this->message = $message;
    }
}
