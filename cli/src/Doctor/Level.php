<?php

declare(strict_types=1);

namespace Stix\Doctor;

enum Level: int
{
    case Error = 0;
    case Warning = 1;
    case Info = 2;

    public function label(): string
    {
        return match ($this) {
            self::Error => 'Errores',
            self::Warning => 'Avisos',
            self::Info => 'Información',
        };
    }
}
