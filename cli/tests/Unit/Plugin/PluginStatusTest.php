<?php

declare(strict_types=1);

use Stix\Plugin\PluginStatus;

it('tiene una etiqueta en español para cada estado', function (PluginStatus $status, string $label) {
    expect($status->label())->toBe($label);
})->with([
    [PluginStatus::Ok, 'ok'],
    [PluginStatus::Modified, 'commit distinto'],
    [PluginStatus::Uninitialized, 'sin inicializar'],
    [PluginStatus::Missing, 'falta la carpeta'],
    [PluginStatus::Unregistered, 'sin registrar'],
]);

it('sabe si hay código en disco', function () {
    expect(PluginStatus::Ok->hasCheckout())->toBeTrue()
        ->and(PluginStatus::Modified->hasCheckout())->toBeTrue()
        ->and(PluginStatus::Unregistered->hasCheckout())->toBeTrue()
        ->and(PluginStatus::Uninitialized->hasCheckout())->toBeFalse()
        ->and(PluginStatus::Missing->hasCheckout())->toBeFalse();
});
