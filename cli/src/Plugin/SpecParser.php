<?php

declare(strict_types=1);

namespace Stix\Plugin;

/**
 * Convierte lo que escribe el usuario (user/repo o URL) en un PluginSpec.
 *
 * Las regex vienen del antiguo cli/validations/strings.sh
 * (string::check::user_repo y string::check::url::git).
 */
final readonly class SpecParser
{
    private const string USER_REPO = '#^[a-zA-Z0-9.\-_]+/[a-zA-Z0-9.\-_]+$#';
    private const string GIT_URL = '#^https://(github|gitlab)\.com/(.+)/(.+)(\.git)?$#';
    private const string LOCAL_URL = '#^file:///.+$#';
    private const string SEGMENT = '#^[A-Za-z0-9._-]+$#';

    /**
     * @param bool $allowLocal acepta también URLs file:// (pensado para tests)
     */
    public function __construct(private bool $allowLocal = false)
    {
    }

    public function isUserRepo(string $value): bool
    {
        return preg_match(self::USER_REPO, $value) === 1;
    }

    public function isGitUrl(string $value): bool
    {
        return preg_match(self::GIT_URL, $value) === 1
            || ($this->allowLocal && preg_match(self::LOCAL_URL, $value) === 1);
    }

    /**
     * @throws InvalidSpecException
     */
    public function parse(string $repo, string $category, ?string $name = null): PluginSpec
    {
        $repo = trim($repo);
        $url = $this->isUserRepo($repo) ? "https://github.com/{$repo}.git" : $repo;

        if (!$this->isGitUrl($url)) {
            throw new InvalidSpecException("repo inválido (usa user/repo o una URL https de github/gitlab): {$repo}");
        }

        $this->assertSegment('categoría', $category);

        $name ??= self::nameFromUrl($url);
        $this->assertSegment('nombre', $name);

        return new PluginSpec($url, $category, $name);
    }

    /** https://github.com/folke/flash.nvim.git -> flash.nvim */
    public static function nameFromUrl(string $url): string
    {
        $base = basename(rtrim($url, '/'));

        return str_ends_with($base, '.git') ? substr($base, 0, -4) : $base;
    }

    /** Normaliza una URL para comparar (sin .git, sin / final, sin mayúsculas). */
    public static function normalizeUrl(string $url): string
    {
        $url = strtolower(rtrim(trim($url), '/'));

        return str_ends_with($url, '.git') ? substr($url, 0, -4) : $url;
    }

    private function assertSegment(string $label, string $value): void
    {
        if (preg_match(self::SEGMENT, $value) !== 1 || $value === '.' || $value === '..') {
            throw new InvalidSpecException("{$label} inválido (solo letras, números, '.', '-' y '_'): '{$value}'");
        }
    }
}
