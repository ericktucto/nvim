<?php

declare(strict_types=1);

namespace Stix\Ai;

/**
 * Explica un plugin en lenguaje natural.
 */
interface Explainer
{
    /** Modelo que genera la explicación (para mostrarlo y para la clave de caché). */
    public function model(): string;

    /**
     * Devuelve la explicación en trozos, a medida que se genera.
     *
     * @return iterable<string>
     * @throws ExplainerException
     */
    public function explain(ExplainRequest $request): iterable;
}
