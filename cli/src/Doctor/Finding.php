<?php

declare(strict_types=1);

namespace Stix\Doctor;

final readonly class Finding
{
    public function __construct(
        public Level $level,
        /** plugin (`categoria/nombre`), archivo o ruta a la que se refiere */
        public string $subject,
        public string $message,
        /** cómo arreglarlo, si hay algo que hacer */
        public ?string $hint = null,
    ) {
    }
}
