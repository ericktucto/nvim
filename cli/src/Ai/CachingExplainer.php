<?php

declare(strict_types=1);

namespace Stix\Ai;

/**
 * Guarda cada explicación en disco. La clave sale del modelo y del prompt
 * completo (README y archivos de config incluidos): si nada cambió, repetir
 * la pregunta no vuelve a llamar a la API.
 */
final class CachingExplainer implements Explainer
{
    /** true si la última explicación salió de la caché. */
    private bool $lastWasCached = false;

    public function __construct(
        private readonly Explainer $inner,
        private readonly string $directory,
        private readonly bool $refresh = false,
    ) {
    }

    /** `${XDG_CACHE_HOME:-~/.cache}/stix/explain` */
    public static function defaultDirectory(): string
    {
        $base = getenv('XDG_CACHE_HOME');
        if ($base === false || $base === '') {
            $home = getenv('HOME');
            $base = ($home !== false && $home !== '' ? $home : sys_get_temp_dir()) . '/.cache';
        }

        return "{$base}/stix/explain";
    }

    public function model(): string
    {
        return $this->inner->model();
    }

    public function lastWasCached(): bool
    {
        return $this->lastWasCached;
    }

    public function path(ExplainRequest $request): string
    {
        $key = hash('sha256', implode("\0", [
            $this->inner->model(),
            PromptBuilder::VERSION,
            PromptBuilder::system(),
            PromptBuilder::user($request),
        ]));

        return sprintf('%s/%s-%s-%s.md', $this->directory, $request->plugin->category, $request->plugin->name, substr($key, 0, 12));
    }

    /**
     * @return \Generator<int, string>
     */
    public function explain(ExplainRequest $request): \Generator
    {
        $path = $this->path($request);

        if (!$this->refresh && is_file($path)) {
            $this->lastWasCached = true;
            yield (string) file_get_contents($path);

            return;
        }

        $this->lastWasCached = false;
        $text = '';
        foreach ($this->inner->explain($request) as $chunk) {
            $text .= $chunk;
            yield $chunk;
        }

        // solo se guarda si terminó bien (si hubo excepción no se llega aquí)
        if (trim($text) !== '' && (is_dir($this->directory) || @mkdir($this->directory, 0o700, recursive: true))) {
            @file_put_contents($path, $text);
        }
    }
}
