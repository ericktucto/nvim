<?php

declare(strict_types=1);

namespace Stix\Inspect;

enum UsageKind: string
{
    /** Lo usas en un archivo de tu config que se carga. */
    case Config = 'config';

    /** Otro plugin que usas lo requiere al cargarse. */
    case Dependency = 'dependency';

    /** Otro plugin que usas lo requiere solo dentro de una función o con pcall (integración opcional). */
    case Optional = 'optional';

    /** Solo aparece en archivos de tu config que no se cargan. */
    case Inactive = 'inactive';

    /** Trae temas (colors/) y no se ve un `colorscheme` que los use; puede que lo elijas a mano o con themery. */
    case Theme = 'theme';

    /** Sin módulos Lua: funciona solo por estar instalado (plugin/, ftplugin/, syntax/…). */
    case Runtime = 'runtime';

    /** No tiene lua/, colors/ ni carpetas de runtime: no le aporta nada a Neovim. */
    case NotAPlugin = 'not-a-plugin';

    /** No se encontró ningún uso. */
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Config => 'lo usas en tu config',
            self::Dependency => 'dependencia de otro plugin',
            self::Optional => 'integración opcional de otro plugin',
            self::Inactive => 'solo en archivos que no se cargan',
            self::Theme => 'tema',
            self::Runtime => 'se carga solo (sin módulos Lua)',
            self::NotAPlugin => 'no parece un plugin de Neovim',
            self::None => 'sin uso',
        };
    }
}
