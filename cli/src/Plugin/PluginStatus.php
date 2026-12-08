<?php

declare(strict_types=1);

namespace Stix\Plugin;

/**
 * Estado de un plugin respecto a git (submódulo registrado o no).
 */
enum PluginStatus: string
{
    /** Submódulo registrado e inicializado, en el commit registrado. */
    case Ok = 'ok';

    /** Submódulo con un HEAD distinto del commit registrado en el índice. */
    case Modified = 'modified';

    /** Registrado y con carpeta, pero sin clonar (falta `git submodule update --init`). */
    case Uninitialized = 'uninitialized';

    /** Registrado en .gitmodules, pero su carpeta no existe. */
    case Missing = 'missing';

    /** Clon dentro de pack/ que no está en .gitmodules. */
    case Unregistered = 'unregistered';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'ok',
            self::Modified => 'commit distinto',
            self::Uninitialized => 'sin inicializar',
            self::Missing => 'falta la carpeta',
            self::Unregistered => 'sin registrar',
        };
    }

    /** ¿Hay un clon con código en disco? */
    public function hasCheckout(): bool
    {
        return in_array($this, [self::Ok, self::Modified, self::Unregistered], true);
    }
}
