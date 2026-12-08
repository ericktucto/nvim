<?php

declare(strict_types=1);

namespace Stix\Support;

final class Filesystem
{
    /**
     * Borra un archivo o directorio de forma recursiva, sin seguir symlinks.
     *
     * Tolera archivos que desaparecen mientras borra (por ejemplo, cuando
     * un `git clone` cancelado con Ctrl+C también está limpiando lo suyo).
     */
    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            /** @var \SplFileInfo $item */
            foreach ($items as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
        } catch (\UnexpectedValueException) {
            // un subdirectorio desapareció mientras se recorría
        }

        @rmdir($path);
    }

    /**
     * Borra los directorios vacíos que van de $path hacia arriba, sin pasar de $stop.
     * Sirve para no dejar pack/<categoria>/start vacíos si un clon falla.
     */
    public static function removeEmptyParents(string $path, string $stop): void
    {
        $stop = rtrim($stop, '/');
        $dir = dirname($path);

        while (str_starts_with($dir, $stop . '/') && is_dir($dir) && self::isEmptyDir($dir)) {
            rmdir($dir);
            $dir = dirname($dir);
        }
    }

    private static function isEmptyDir(string $dir): bool
    {
        $entries = scandir($dir);

        return $entries !== false && count($entries) === 2;
    }
}
