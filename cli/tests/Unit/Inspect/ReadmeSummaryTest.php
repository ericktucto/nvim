<?php

declare(strict_types=1);

use Stix\Inspect\ReadmeSummary;
use Stix\Support\Filesystem;

describe('firstParagraph', function () {
    it('saca el primer párrafo de prosa', function (string $markdown, ?string $expected) {
        expect(ReadmeSummary::firstParagraph($markdown))->toBe($expected);
    })->with([
        'simple' => ["# gitsigns.nvim\n\nDeep buffer integration for Git\n\n## Preview", 'Deep buffer integration for Git'],
        'badges y título' => [
            "# lualine.nvim\n\n[![CI](https://x/badge.svg)](https://x) ![license](https://img/x.svg)\n\nA blazing fast statusline.\n",
            'A blazing fast statusline.',
        ],
        'comentario HTML de varias líneas' => [
            "<!-- panvimdoc-ignore-start\nalgo\n-->\nA neovim plugin to persist terminals\n",
            'A neovim plugin to persist terminals',
        ],
        'h1 HTML en varias líneas y párrafo HTML' => [
            "<h1 align=\"center\">\n  toggleterm.nvim\n</h1>\n\n<p align=\"center\">A <i>neovim</i> plugin to persist terminals</p>\n",
            'A neovim plugin to persist terminals',
        ],
        'links y énfasis' => [
            "# x\n\nA plugin inspired by [conflict-marker.vim](https://github.com/x) with **bold** and *italic* text.",
            'A plugin inspired by conflict-marker.vim with bold and italic text.',
        ],
        'salta URL suelta, listas y bloques de código' => [
            "# x\n\nhttps://user-images.example.com/demo.mov\n\n- item one\n- item two\n\n```lua\nrequire('x')\n```\n\nThe real description here.",
            'The real description here.',
        ],
        'salta párrafos muy cortos' => ["# x\n\ntoggleterm.nvim\n\nAutomatic updates\n\nFile explorer written in Lua.", 'File explorer written in Lua.'],
        'un título largo es la descripción' => ["# A File Explorer For Neovim Written In Lua\n\n   Automatic updates\n", 'A File Explorer For Neovim Written In Lua'],
        'menú de navegación' => ["# fzf\n\n[Quickstart](#q) • [Install](#i) • [Usage](#u)\n\nFuzzy finder for neovim.", 'Fuzzy finder for neovim.'],
        'notas al pie y escapes' => ["# x\n\nProvides Nerd Font [^1] icons with O(N \\* M) cost.", 'Provides Nerd Font icons with O(N * M) cost.'],
        'emoji intacto' => ["# x\n\nA snazzy 💅 buffer line for Neovim.", 'A snazzy 💅 buffer line for Neovim.'],
        'sin prosa' => ["# x\n\n![img](a.png)\n\n## Features\n", null],
        'vacío' => ['', null],
    ]);

    it('tolera UTF-8 inválido', function () {
        expect(ReadmeSummary::firstParagraph("# x\n\nA plugin with a bad byte \xff in the text."))
            ->toStartWith('A plugin with a bad byte');
    });
});

describe('find', function () {
    beforeEach(function () {
        $this->dir = tree(['README-Win.md' => 'win', 'readme.md' => 'main', 'LICENSE' => 'x']);
    });

    afterEach(function () {
        Filesystem::remove($this->dir);
    });

    it('prefiere README.md (sin importar mayúsculas) a README-algo.md', function () {
        expect(basename((string) ReadmeSummary::find($this->dir)))->toBe('readme.md');
    });

    it('usa README-algo.md si no hay otro', function () {
        unlink("{$this->dir}/readme.md");

        expect(basename((string) ReadmeSummary::find($this->dir)))->toBe('README-Win.md');
    });

    it('devuelve null si no hay README', function () {
        foreach (glob("{$this->dir}/{readme.md,README-Win.md}", GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }

        expect(ReadmeSummary::find($this->dir))->toBeNull();
    });
});

it('trunca sin partir palabras', function () {
    expect(ReadmeSummary::truncate('A blazing fast and easy to configure statusline', 20))->toBe('A blazing fast and…')
        ->and(ReadmeSummary::truncate('corto', 20))->toBe('corto')
        ->and(mb_strlen(ReadmeSummary::truncate(str_repeat('x', 50), 20)))->toBe(20);
});
