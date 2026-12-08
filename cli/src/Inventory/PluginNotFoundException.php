<?php

declare(strict_types=1);

namespace Stix\Inventory;

final class PluginNotFoundException extends \InvalidArgumentException
{
    /**
     * @param list<string> $candidates ids `categoria/nombre` parecidos (o los que coinciden, si es ambiguo)
     */
    public function __construct(
        public readonly string $query,
        public readonly array $candidates,
        public readonly bool $ambiguous = false,
    ) {
        $message = $ambiguous
            ? sprintf('"%s" es ambiguo; usa uno de: %s', $query, implode(', ', $candidates))
            : sprintf('no hay ningún plugin "%s"', $query)
                . ($candidates === [] ? '' : sprintf('. ¿Quisiste decir: %s?', implode(', ', $candidates)));

        parent::__construct($message);
    }
}
