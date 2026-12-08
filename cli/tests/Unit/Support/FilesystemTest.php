<?php

declare(strict_types=1);

use Stix\Support\Filesystem;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/stix-fs-' . bin2hex(random_bytes(4));
    mkdir($this->tmp);
});

afterEach(function () {
    exec('rm -rf ' . escapeshellarg($this->tmp));
});

describe('remove', function () {
    it('borra un archivo', function () {
        touch("{$this->tmp}/a.txt");

        Filesystem::remove("{$this->tmp}/a.txt");

        expect("{$this->tmp}/a.txt")->not->toBeFile();
    });

    it('borra un directorio con contenido, incluidos archivos de solo lectura (como los objetos de git)', function () {
        mkdir("{$this->tmp}/repo/.git/objects/ab", recursive: true);
        file_put_contents("{$this->tmp}/repo/.git/objects/ab/cdef", 'x');
        chmod("{$this->tmp}/repo/.git/objects/ab/cdef", 0444);
        touch("{$this->tmp}/repo/README.md");

        Filesystem::remove("{$this->tmp}/repo");

        expect("{$this->tmp}/repo")->not->toBeDirectory();
    });

    it('no sigue symlinks: borra el enlace, no lo que apunta', function () {
        mkdir("{$this->tmp}/importante");
        touch("{$this->tmp}/importante/no-borrar");
        mkdir("{$this->tmp}/plugin");
        symlink("{$this->tmp}/importante", "{$this->tmp}/plugin/enlace");
        symlink("{$this->tmp}/importante", "{$this->tmp}/enlace-directo");

        Filesystem::remove("{$this->tmp}/plugin");
        Filesystem::remove("{$this->tmp}/enlace-directo");

        expect("{$this->tmp}/plugin")->not->toBeDirectory()
            ->and(is_link("{$this->tmp}/enlace-directo"))->toBeFalse()
            ->and("{$this->tmp}/importante/no-borrar")->toBeFile();
    });

    it('no falla si la ruta no existe', function () {
        expect(fn () => Filesystem::remove("{$this->tmp}/no-existe"))->not->toThrow(Throwable::class);
    });
});

describe('removeEmptyParents', function () {
    it('borra los padres vacíos hasta el tope, sin borrar el tope', function () {
        mkdir("{$this->tmp}/pack/test/start", recursive: true);

        Filesystem::removeEmptyParents("{$this->tmp}/pack/test/start/plugin", $this->tmp);

        expect("{$this->tmp}/pack")->not->toBeDirectory()
            ->and($this->tmp)->toBeDirectory();
    });

    it('se detiene en el primer padre que no está vacío', function () {
        mkdir("{$this->tmp}/pack/test/start", recursive: true);
        touch("{$this->tmp}/pack/test/otro");

        Filesystem::removeEmptyParents("{$this->tmp}/pack/test/start/plugin", $this->tmp);

        expect("{$this->tmp}/pack/test/start")->not->toBeDirectory()
            ->and("{$this->tmp}/pack/test")->toBeDirectory();
    });

    it('no toca nada fuera del tope', function () {
        mkdir("{$this->tmp}/vacio/raiz", recursive: true);

        Filesystem::removeEmptyParents("{$this->tmp}/vacio/raiz/x", "{$this->tmp}/vacio/raiz");

        expect("{$this->tmp}/vacio/raiz")->toBeDirectory();
    });
});
