<?php

declare(strict_types=1);

use Stix\Inspect\LicenseDetector;
use Stix\Support\Filesystem;

it('reconoce la licencia por su texto', function (string $text, ?string $expected) {
    expect(LicenseDetector::detect($text))->toBe($expected);
})->with([
    'MIT' => ["MIT License\n\nPermission is hereby granted, free of charge, to any person", 'MIT'],
    'Apache' => ["Apache License\nVersion 2.0, January 2004", 'Apache-2.0'],
    'GPL-3' => ["GNU GENERAL PUBLIC LICENSE\nVersion 3, 29 June 2007", 'GPL-3.0'],
    'GPL-2' => ["GNU GENERAL PUBLIC LICENSE\nVersion 2, June 1991", 'GPL-2.0'],
    'LGPL-3' => ["GNU LESSER GENERAL PUBLIC LICENSE\nVersion 3, 29 June 2007", 'LGPL-3.0'],
    'MPL' => ["Mozilla Public License Version 2.0\n==================", 'MPL-2.0'],
    'BSD-3' => ['Redistribution and use in source and binary forms ... Neither the name of the copyright holder', 'BSD-3-Clause'],
    'BSD-2' => ['Redistribution and use in source and binary forms, with or without modification', 'BSD-2-Clause'],
    'Unlicense' => ['This is free and unencumbered software released into the public domain.', 'Unlicense'],
    'desconocida' => ['Todos los derechos reservados.', null],
]);

it('encuentra el archivo de licencia', function (array $files, ?string $expected) {
    $dir = tree($files);

    try {
        $found = LicenseDetector::find($dir);
        expect($found === null ? null : basename($found))->toBe($expected);
    } finally {
        Filesystem::remove($dir);
    }
})->with([
    'LICENSE.md' => [['LICENSE.md' => 'MIT', 'README.md' => 'x'], 'LICENSE.md'],
    'COPYING' => [['COPYING' => 'x'], 'COPYING'],
    'LICENCE.txt' => [['LICENCE.txt' => 'x'], 'LICENCE.txt'],
    'sin licencia' => [['README.md' => 'x'], null],
]);
