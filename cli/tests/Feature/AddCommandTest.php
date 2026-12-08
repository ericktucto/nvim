<?php

declare(strict_types=1);

use Stix\Command\AddCommand;
use Stix\Tests\Support\GitSandbox;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    $this->sandbox = GitSandbox::create();
});

afterEach(function () {
    $this->sandbox->destroy();
});

describe('agrega', function () {
    it('varias extensiones como submódulos, con el mismo layout que los existentes', function () {
        $tester = stixAdd($this->sandbox, ['repos' => [
            $this->sandbox->url('plugin-a'),
            $this->sandbox->url('plugin-b'),
        ], '--jobs' => '2']);

        expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
            ->and($tester->getDisplay())->toContain('Clonando 2 extensión(es) con 2 job(s)');

        $status = $this->sandbox->git('submodule', 'status');
        foreach (['plugin-a', 'plugin-b'] as $name) {
            $path = "pack/test/start/{$name}";

            expect($status)->toContain($path)
                ->and(trim($this->sandbox->git('config', '-f', '.gitmodules', "submodule.{$path}.url")))
                ->toBe($this->sandbox->url($name))
                // .git es un archivo que apunta a .git/modules/<ruta>
                ->and($this->sandbox->path("{$path}/.git"))->toBeFile()
                ->and($this->sandbox->path(".git/modules/{$path}"))->toBeDirectory()
                ->and($this->sandbox->path("{$path}/README.md"))->toBeFile();
        }

        expect($this->sandbox->git('diff', '--cached', '--name-only'))
            ->toContain('.gitmodules')
            ->toContain('pack/test/start/plugin-a')
            ->toContain('pack/test/start/plugin-b');
    });

    it('con el nombre de carpeta que se pida en --name', function () {
        $tester = stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')], '--name' => 'mi-plugin']);

        expect($tester->getStatusCode())->toBe(Command::SUCCESS, $tester->getDisplay())
            ->and($this->sandbox->path('pack/test/start/mi-plugin/README.md'))->toBeFile();
    });

    it('usa submodule.fetchJobs cuando no se pasa --jobs', function () {
        $this->sandbox->git('config', 'submodule.fetchJobs', '1');

        $tester = stixAdd($this->sandbox, ['repos' => [
            $this->sandbox->url('plugin-a'),
            $this->sandbox->url('plugin-b'),
        ]]);

        expect($tester->getDisplay())->toContain('con 1 job(s)');
    });

    it('nunca usa más jobs que extensiones', function () {
        $tester = stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')], '--jobs' => '16']);

        expect($tester->getDisplay())->toContain('con 1 job(s)');
    });
});

describe('valida la entrada', function () {
    it('rechaza --name con varios repos', function () {
        $tester = stixAdd($this->sandbox, ['repos' => [
            $this->sandbox->url('plugin-a'),
            $this->sandbox->url('plugin-b'),
        ], '--name' => 'x']);

        expect($tester->getStatusCode())->toBe(Command::INVALID)
            ->and($this->sandbox->path('pack'))->not->toBeDirectory();
    });

    it('exige --category', function () {
        $tester = stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')], '--category' => null]);

        expect($tester->getStatusCode())->toBe(Command::INVALID)
            ->and($tester->getDisplay())->toContain('Falta --category');
    });

    it('rechaza un --jobs que no sea entero positivo', function (string $jobs) {
        $tester = stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')], '--jobs' => $jobs]);

        expect($tester->getStatusCode())->toBe(Command::INVALID);
    })->with(['0', 'abc', '1.5']);

    it('exige que --root sea un repo git', function () {
        $tester = stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')], '--root' => $this->sandbox->tmp]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('no es un repositorio git');
    });

    it('con el parser por defecto rechaza URLs locales', function () {
        $tester = new CommandTester(new AddCommand($this->sandbox->root));
        $tester->execute(['repos' => [$this->sandbox->url('plugin-a')], '--category' => 'test']);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('repo inválido');
    });
});

describe('salta lo que no se puede agregar', function () {
    it('y aun así agrega el resto', function () {
        expect(stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')]])->getStatusCode())
            ->toBe(Command::SUCCESS);
        mkdir($this->sandbox->path('pack/test/start/plugin-c'), recursive: true);

        $tester = stixAdd($this->sandbox, ['repos' => [
            $this->sandbox->url('plugin-a'),          // ya registrado
            $this->sandbox->url('plugin-b'),          // válido
            $this->sandbox->url('plugin-b') . '.git', // repetido (misma URL normalizada)
            $this->sandbox->url('plugin-c'),          // la carpeta ya existe
            'https://example.com/x/y',                // URL inválida
        ]]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())
            ->toContain('ya está registrado en .gitmodules')
            ->toContain('repetido en los argumentos')
            ->toContain('la carpeta ya existe')
            ->toContain('repo inválido')
            ->toContain('1 extensión(es) agregada(s)')
            ->toContain('4 extensión(es) no se pudieron agregar')
            ->and($this->sandbox->path('.git/modules/pack/test/start/plugin-b'))->toBeDirectory();
    });

    it('si quedan restos de un submódulo anterior en .git/modules', function () {
        mkdir($this->sandbox->path('.git/modules/pack/test/start/plugin-a'), recursive: true);

        $tester = stixAdd($this->sandbox, ['repos' => [$this->sandbox->url('plugin-a')]]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('quedan restos de un submódulo anterior')
            ->and($this->sandbox->path('pack/test/start/plugin-a'))->not->toBeDirectory();
    });

    it('y limpia la carpeta cuando el clon falla', function () {
        $tester = stixAdd($this->sandbox, ['repos' => ["file://{$this->sandbox->tmp}/fixtures/no-existe"]]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('git clone falló')
            ->and($this->sandbox->path('pack'))->not->toBeDirectory()
            ->and($this->sandbox->path('.gitmodules'))->not->toBeFile();
    });
});
