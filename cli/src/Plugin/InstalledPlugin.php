<?php

declare(strict_types=1);

namespace Stix\Plugin;

/**
 * Un plugin que está (o debería estar) en pack/<categoria>/<start|opt>/<nombre>.
 */
final readonly class InstalledPlugin
{
    public function __construct(
        public string $category,
        public string $name,
        public PluginStatus $status,
        /** 'start' (se carga al iniciar) u 'opt' (se carga con :packadd) */
        public string $loading = 'start',
        public ?string $url = null,
        /** commit registrado en el índice del superproyecto (gitlink) */
        public ?string $registeredSha = null,
        /** commit en el que está el clon */
        public ?string $head = null,
        /** fecha del commit HEAD (YYYY-MM-DD) */
        public ?string $date = null,
        /** salida de `git describe --tags` para HEAD, si hay tags */
        public ?string $describe = null,
    ) {
    }

    public function path(): string
    {
        return "pack/{$this->category}/{$this->loading}/{$this->name}";
    }

    public function id(): string
    {
        return "{$this->category}/{$this->name}";
    }

    /**
     * Versión legible:
     * - `v1.10.2` si HEAD está justo en un tag,
     * - `v2.13.1+3` si va 3 commits después del tag,
     * - el commit corto si no hay tags.
     */
    public function version(): ?string
    {
        if ($this->describe !== null && $this->describe !== '') {
            if (preg_match('/^(.+)-(\d+)-g[0-9a-f]+$/', $this->describe, $m) === 1) {
                return "{$m[1]}+{$m[2]}";
            }

            return $this->describe;
        }

        return $this->head !== null ? substr($this->head, 0, 7) : null;
    }

    /** `owner/repo` para URLs de GitHub o GitLab; si no, la URL tal cual. */
    public function slug(): ?string
    {
        if ($this->url === null) {
            return null;
        }

        if (preg_match('#^(?:https://|git@)(?:github|gitlab)\.com[/:](.+?)(?:\.git)?/?$#', $this->url, $m) === 1) {
            return $m[1];
        }

        return $this->url;
    }
}
