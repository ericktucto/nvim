<?php

declare(strict_types=1);

namespace Stix\Inventory;

/**
 * Qué hay de nuevo en el remoto de un plugin.
 */
final readonly class UpdateStatus
{
    public function __construct(
        /** commits en origin/HEAD que el clon no tiene (null si no se pudo saber) */
        public ?int $behind = null,
        /** tag de versión más nuevo que el clon todavía no tiene */
        public ?string $latestTag = null,
        public ?string $error = null,
    ) {
    }

    public function isUpToDate(): bool
    {
        return $this->error === null && $this->behind === 0 && $this->latestTag === null;
    }

    public function hasUpdates(): bool
    {
        return $this->error === null && (($this->behind ?? 0) > 0 || $this->latestTag !== null);
    }

    public function describe(): string
    {
        if ($this->error !== null) {
            return "error: {$this->error}";
        }

        $parts = [];
        if ($this->behind === null) {
            $parts[] = 'sin origin/HEAD';
        } elseif ($this->behind > 0) {
            $parts[] = "{$this->behind} commit(s)";
        }

        if ($this->latestTag !== null) {
            $parts[] = "nuevo tag {$this->latestTag}";
        }

        return $parts === [] ? 'al día' : implode(', ', $parts);
    }
}
