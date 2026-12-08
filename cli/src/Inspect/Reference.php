<?php

declare(strict_types=1);

namespace Stix\Inspect;

/**
 * Un lugar de tu config que apunta a un plugin (o a un módulo que no existe).
 */
final readonly class Reference
{
    public const string REQUIRE = 'require';
    public const string COMMAND = 'command';
    public const string COLORSCHEME = 'colorscheme';

    public function __construct(
        /** archivo relativo a la raíz de la config */
        public string $file,
        public int $line,
        /** self::REQUIRE, self::COMMAND o self::COLORSCHEME */
        public string $kind,
        /** módulo, comando o tema */
        public string $name,
        /** @var list<string> ids de los plugins que lo definen ([] = no está instalado) */
        public array $plugins,
        /** el archivo se carga al iniciar Neovim (o al abrir un tipo de archivo) */
        public bool $active,
        /** dentro de una función o con pcall: no rompe la carga del archivo */
        public bool $soft = false,
        /** el módulo es de tu propio lua/ (p. ej. stixcode.x), no de un plugin */
        public bool $ownNamespace = false,
    ) {
    }

    public function location(): string
    {
        return "{$this->file}:{$this->line}";
    }

    public function describe(): string
    {
        return match ($this->kind) {
            self::REQUIRE => "require(\"{$this->name}\")",
            self::COMMAND => ":{$this->name}",
            default => "colorscheme {$this->name}",
        };
    }
}
