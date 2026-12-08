<?php

declare(strict_types=1);

use Stix\Plugin\InvalidSpecException;
use Stix\Plugin\SpecParser;

// Mismos casos que tenía cli/tests/validations/strings_test.sh (bashunit).
dataset('urls', [
    'https://github.com/ericktucto/nvim.git',
    'https://github.com/ericktucto/nvim',
    'https://gitlab.com/gabmus/vim-blueprint.git',
    'https://gitlab.com/gabmus/vim-blueprint',
]);

dataset('user repos', [
    'erick-tucto/nvim',
    'ericktucto/nvim',
    'ericktucto/nvim-plugin',
    'erick-tucto/nvim-plugin',
    'folke/flash.nvim',
]);

describe('reconocimiento', function () {
    it('acepta URLs https de github y gitlab', function (string $url) {
        expect((new SpecParser())->isGitUrl($url))->toBeTrue();
    })->with('urls');

    it('acepta user/repo', function (string $repo) {
        expect((new SpecParser())->isUserRepo($repo))->toBeTrue();
    })->with('user repos');

    it('no confunde una URL con user/repo', function (string $url) {
        expect((new SpecParser())->isUserRepo($url))->toBeFalse();
    })->with('urls');
});

describe('parse', function () {
    it('convierte user/repo en una URL de github', function () {
        $spec = (new SpecParser())->parse('folke/flash.nvim', 'core');

        expect($spec)
            ->url->toBe('https://github.com/folke/flash.nvim.git')
            ->category->toBe('core')
            ->name->toBe('flash.nvim');
    });

    it('saca el nombre de la URL, sin .git ni / final', function (string $url) {
        expect((new SpecParser())->parse($url, 'x')->name)->toBe('vim-blueprint');
    })->with([
        'https://gitlab.com/gabmus/vim-blueprint.git',
        'https://gitlab.com/gabmus/vim-blueprint/',
        'https://gitlab.com/gabmus/vim-blueprint',
    ]);

    it('respeta un nombre explícito', function () {
        expect((new SpecParser())->parse('ibhagwan/fzf-lua', 'widgets', 'fzf')->path())
            ->toBe('pack/widgets/start/fzf');
    });

    it('quita espacios alrededor del repo', function () {
        expect((new SpecParser())->parse('  folke/flash.nvim ', 'core')->name)->toBe('flash.nvim');
    });

    it('rechaza repos inválidos', function (string $repo) {
        (new SpecParser())->parse($repo, 'core');
    })->throws(InvalidSpecException::class, 'repo inválido')->with([
        'sin usuario' => 'foo',
        'http' => 'http://github.com/a/b.git',
        'ssh' => 'git@github.com:a/b.git',
        'otro host' => 'https://example.com/a/b.git',
        'file sin permiso' => 'file:///tmp/repo',
        'vacío' => '',
    ]);

    it('rechaza categorías o nombres que se salen de pack/', function (string $category, ?string $name) {
        (new SpecParser())->parse('folke/flash.nvim', $category, $name);
    })->throws(InvalidSpecException::class)->with([
        'categoría con /' => ['../core', null],
        'categoría vacía' => ['', null],
        'categoría ..' => ['..', null],
        'nombre con /' => ['core', 'a/b'],
        'nombre ..' => ['core', '..'],
        'nombre .' => ['core', '.'],
        'nombre con espacio' => ['core', 'mi plugin'],
    ]);

    it('acepta file:// solo si se permite', function () {
        expect((new SpecParser(allowLocal: true))->parse('file:///tmp/fixtures/plugin-a', 'test')->name)
            ->toBe('plugin-a');
    });
});

describe('utilidades', function () {
    it('normaliza URLs para compararlas', function (string $url) {
        expect(SpecParser::normalizeUrl($url))->toBe('https://github.com/folke/flash.nvim');
    })->with([
        'https://github.com/folke/flash.nvim',
        'https://github.com/folke/flash.nvim.git',
        'https://github.com/folke/flash.nvim.git/',
        'https://github.com/Folke/Flash.nvim',
        ' https://github.com/folke/flash.nvim ',
    ]);

    it('obtiene el nombre de una URL', function () {
        expect(SpecParser::nameFromUrl('https://github.com/nvim-lua/plenary.nvim.git'))->toBe('plenary.nvim');
    });
});
