<?php

declare(strict_types=1);

use Stix\Git\GitException;
use Stix\Git\Repository;
use Stix\Tests\Support\GitSandbox;

beforeEach(function () {
    $this->sandbox = GitSandbox::create(['plugin-a']);
    $this->repo = Repository::discover($this->sandbox->root);
});

afterEach(function () {
    $this->sandbox->destroy();
});

describe('discover', function () {
    it('encuentra la raíz aunque se le pase un subdirectorio', function () {
        mkdir($this->sandbox->path('lua/stixcode'), recursive: true);

        expect(Repository::discover($this->sandbox->path('lua/stixcode'))->root)
            ->toBe(realpath($this->sandbox->root));
    });

    it('falla fuera de un repo git', function () {
        Repository::discover($this->sandbox->tmp);
    })->throws(GitException::class, 'no es un repositorio git');

    it('falla si el directorio no existe', function () {
        Repository::discover($this->sandbox->path('no-existe'));
    })->throws(GitException::class, 'no existe el directorio');
});

describe('submoduleUrls', function () {
    it('devuelve [] sin .gitmodules', function () {
        expect($this->repo->submoduleUrls())->toBe([]);
    });

    it('lee las URLs de .gitmodules', function () {
        $this->sandbox->git('config', '-f', '.gitmodules', 'submodule.pack/a.url', 'https://github.com/x/a.git');
        $this->sandbox->git('config', '-f', '.gitmodules', 'submodule.pack/b.url', 'https://gitlab.com/y/b');
        $this->sandbox->git('config', '-f', '.gitmodules', 'submodule.pack/b.path', 'pack/b');

        expect($this->repo->submoduleUrls())->toBe(['https://github.com/x/a.git', 'https://gitlab.com/y/b']);
    });
});

describe('fetchJobs', function () {
    it('es null si submodule.fetchJobs no está definido', function () {
        expect($this->repo->fetchJobs())->toBeNull();
    });

    it('lee submodule.fetchJobs (0 = sin valor)', function (string $value, ?int $expected) {
        $this->sandbox->git('config', 'submodule.fetchJobs', $value);

        expect($this->repo->fetchJobs())->toBe($expected);
    })->with([
        'ocho' => ['8', 8],
        'cero' => ['0', null],
    ]);
});

it('ubica el gitdir de un submódulo en .git/modules', function () {
    expect($this->repo->moduleGitDir('pack/core/start/x'))
        ->toBe(realpath($this->sandbox->root) . '/.git/modules/pack/core/start/x');
});

describe('cloneProcess', function () {
    it('prepara un clon sin timeout y sin pedir credenciales', function () {
        $process = $this->repo->cloneProcess('https://github.com/a/b.git', 'pack/x/start/b');

        expect($process->isStarted())->toBeFalse()
            ->and($process->getTimeout())->toBeNull()
            ->and($process->getEnv())->toHaveKey('GIT_TERMINAL_PROMPT', '0')
            ->and($process->getWorkingDirectory())->toBe($this->repo->root);
    });

    it('clona dentro del repo', function () {
        $this->repo->cloneProcess($this->sandbox->url('plugin-a'), 'pack/x/start/plugin-a')->mustRun();

        expect($this->sandbox->path('pack/x/start/plugin-a/README.md'))->toBeFile();
    });
});

it('submoduleAdd lanza GitException si git falla', function () {
    $this->repo->submoduleAdd('file:///no/existe', 'pack/x/start/y');
})->throws(GitException::class, 'git submodule add');

it('absorbGitDirs sin rutas no hace nada', function () {
    expect(fn () => $this->repo->absorbGitDirs([]))->not->toThrow(Throwable::class);
});

describe('submoduleName y removeSubmodule', function () {
    beforeEach(function () {
        // un nombre distinto de la ruta, como lo dejaría `git submodule add --name`
        $this->sandbox->git('clone', '-q', '--', $this->sandbox->url('plugin-a'), 'pack/x/start/a');
        $this->sandbox->git('submodule', 'add', '-q', '--name', 'mi-plugin', '--', $this->sandbox->url('plugin-a'), 'pack/x/start/a');
    });

    it('encuentra el nombre del submódulo por su ruta', function () {
        expect($this->repo->submoduleName('pack/x/start/a'))->toBe('mi-plugin')
            ->and($this->repo->submoduleName('pack/x/start/otro'))->toBeNull();
    });

    it('lo quita del índice, de la carpeta, de .gitmodules y de .git/config', function () {
        $this->repo->removeSubmodule('pack/x/start/a', 'mi-plugin');

        expect($this->repo->submodules())->toBe([])
            ->and($this->repo->gitlinks('pack'))->toBe([])
            ->and($this->sandbox->path('pack/x/start/a'))->not->toBeDirectory()
            ->and($this->sandbox->git('config', '--local', '--name-only', '--list'))->not->toContain('submodule.mi-plugin.');
    });

    it('limpia .gitmodules aunque el gitlink ya no esté en el índice', function () {
        $this->sandbox->git('rm', '-q', '-f', '--cached', '--', 'pack/x/start/a');
        $this->sandbox->git('config', '-f', '.gitmodules', 'submodule.mi-plugin.path', 'pack/x/start/a');

        $this->repo->removeSubmodule('pack/x/start/a', 'mi-plugin');

        expect($this->repo->submodules())->toBe([])
            ->and($this->sandbox->git('diff', '--cached', '--name-only'))->toContain('.gitmodules');
    });
});
