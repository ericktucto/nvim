<?php

declare(strict_types=1);

use Stix\Concurrency\ProcessPool;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** Corre $count × `sleep 0.5` y devuelve cuánto tardó. */
function elapsedForSleeps(int $count, int $concurrency): float
{
    $pool = new ProcessPool($concurrency);
    for ($i = 0; $i < $count; $i++) {
        $pool->add("sleep-{$i}", new Process(['sleep', '0.5']));
    }

    $finished = 0;
    $start = microtime(true);
    $pool->run(function () use (&$finished): void {
        $finished++;
    });

    expect($finished)->toBe($count);

    return microtime(true) - $start;
}

it('corre los procesos en paralelo', function () {
    expect(elapsedForSleeps(count: 4, concurrency: 4))->toBeLessThan(1.2);
});

it('respeta el límite de concurrencia', function () {
    // 4 × 0.5 s con 2 a la vez = 2 tandas ≈ 1 s
    expect(elapsedForSleeps(count: 4, concurrency: 2))
        ->toBeGreaterThanOrEqual(1.0)
        ->toBeLessThan(1.8);
});

it('avisa de cada proceso con su resultado', function () {
    $pool = new ProcessPool(3);
    $pool->add('ok', new Process(['sh', '-c', 'echo hola']));
    $pool->add('falla', new Process(['sh', '-c', 'echo error >&2; exit 3']));

    $results = [];
    $pool->run(function (string $key, Process $process, ?Throwable $error) use (&$results): void {
        expect($error)->toBeNull();
        $results[$key] = [$process->getExitCode(), trim($process->getOutput() . $process->getErrorOutput())];
    });

    expect($results)->toEqualCanonicalizing(['ok' => [0, 'hola'], 'falla' => [3, 'error']]);
});

it('entrega las claves como string aunque sean numéricas', function () {
    $pool = new ProcessPool(1);
    $pool->add('0', new Process(['true']));

    $keys = [];
    $pool->run(function (string $key) use (&$keys): void {
        $keys[] = $key;
    });

    expect($keys)->toBe(['0']);
});

it('avisa de los procesos que no pudieron arrancar', function () {
    $pool = new ProcessPool(2);
    $pool->add('sin-cwd', new Process(['true'], '/no/existe/este/directorio'));
    $pool->add('ok', new Process(['true']));

    $errors = [];
    $pool->run(function (string $key, Process $process, ?Throwable $error) use (&$errors): void {
        $errors[$key] = $error !== null;
    });

    expect($errors)->toEqualCanonicalizing(['ok' => false, 'sin-cwd' => true]);
});

it('corta los procesos que se pasan de su timeout y avisa con la excepción', function () {
    $slow = new Process(['sleep', '5']);
    $slow->setTimeout(0.3);

    $pool = new ProcessPool(2);
    $pool->add('lento', $slow);
    $pool->add('rapido', new Process(['true']));

    $results = [];
    $start = microtime(true);
    $pool->run(function (string $key, Process $process, ?\Throwable $error) use (&$results): void {
        $results[$key] = $error === null ? 'ok' : $error::class;
    });

    expect(microtime(true) - $start)->toBeLessThan(2.0)
        ->and($results)->toBe(['rapido' => 'ok', 'lento' => ProcessTimedOutException::class])
        ->and($slow->isRunning())->toBeFalse();
});

it('stop() mata lo que corre y descarta la cola, aun llamado desde el callback', function () {
    $pool = new ProcessPool(2);
    $pool->add('corto', new Process(['true']));
    $pool->add('largo', new Process(['sleep', '5']));
    $pool->add('en-cola', new Process(['sleep', '5']));

    $finished = [];
    $stopped = [];
    $start = microtime(true);

    // Igual que Ctrl+C: stop() llega mientras run() está en marcha.
    $pool->run(function (string $key) use ($pool, &$finished, &$stopped): void {
        $finished[] = $key;
        $stopped = $pool->stop();
    });

    expect($finished)->toBe(['corto'])
        ->and($stopped)->toBe(['largo', 'en-cola'])
        ->and(microtime(true) - $start)->toBeLessThan(1.0);
});

it('se puede volver a usar después de stop()', function () {
    $pool = new ProcessPool(1);
    $pool->add('a', new Process(['sleep', '5']));
    $pool->stop();

    $pool->add('b', new Process(['true']));
    $finished = [];
    $pool->run(function (string $key) use (&$finished): void {
        $finished[] = $key;
    });

    expect($finished)->toBe(['b']);
});

it('rechaza una concurrencia menor a 1', function () {
    new ProcessPool(0);
})->throws(InvalidArgumentException::class);

it('rechaza claves repetidas', function () {
    $pool = new ProcessPool(1);
    $pool->add('a', new Process(['true']));
    $pool->add('a', new Process(['true']));
})->throws(InvalidArgumentException::class, 'clave duplicada');
