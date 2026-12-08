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
