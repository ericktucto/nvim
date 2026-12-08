<?php

declare(strict_types=1);

namespace Stix\Tests\Support;

use Stix\Ai\Explainer;
use Stix\Ai\ExplainerException;
use Stix\Ai\ExplainRequest;

/**
 * Explainer falso para tests: devuelve trozos fijos, cuenta las llamadas y
 * guarda la última petición. No llama a ninguna API.
 */
final class FakeExplainer implements Explainer
{
    public int $calls = 0;

    public ?ExplainRequest $lastRequest = null;

    /**
     * @param list<string> $chunks
     */
    public function __construct(
        private readonly array $chunks = ['Hola ', 'mundo'],
        private readonly bool $fail = false,
    ) {
    }

    public function model(): string
    {
        return 'fake-model';
    }

    /**
     * @return \Generator<int, string>
     */
    public function explain(ExplainRequest $request): \Generator
    {
        $this->calls++;
        $this->lastRequest = $request;

        foreach ($this->chunks as $chunk) {
            yield $chunk;
        }

        if ($this->fail) {
            throw new ExplainerException('se cortó');
        }
    }
}
