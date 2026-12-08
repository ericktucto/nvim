<?php

declare(strict_types=1);

arch('todo el código usa strict_types')
    ->expect('Stix')
    ->toUseStrictTypes();

arch('no quedan funciones de depuración')
    ->expect(['dd', 'dump', 'var_dump', 'print_r', 'ray'])
    ->not->toBeUsed();

arch('el dominio Plugin es PHP puro (no depende de Symfony ni de git)')
    ->expect('Stix\Plugin')
    ->not->toUse(['Symfony', 'Stix\Git', 'Stix\Command']);

arch('el pool de concurrencia no conoce git ni los comandos')
    ->expect('Stix\Concurrency')
    ->not->toUse(['Stix\Git', 'Stix\Command']);

arch('el análisis de plugins y config solo lee archivos (sin Symfony, git ni la API)')
    ->expect(['Stix\Inspect', 'Stix\Doctor'])
    ->not->toUse(['Symfony', 'Stix\Git', 'Stix\Command', 'Stix\Inventory']);

arch('solo Stix\Ai habla con la API de Anthropic')
    ->expect(['Stix\Command', 'Stix\Concurrency', 'Stix\Doctor', 'Stix\Git', 'Stix\Inspect', 'Stix\Inventory', 'Stix\Plugin', 'Stix\Support'])
    ->not->toUse('Anthropic');

arch('las excepciones propias extienden las de PHP')
    ->expect('Stix\Git\GitException')->toExtend(RuntimeException::class)
    ->and('Stix\Plugin\InvalidSpecException')->toExtend(InvalidArgumentException::class)
    ->and('Stix\Inventory\PluginNotFoundException')->toExtend(InvalidArgumentException::class)
    ->and('Stix\Ai\ExplainerException')->toExtend(RuntimeException::class);
