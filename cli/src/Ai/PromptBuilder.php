<?php

declare(strict_types=1);

namespace Stix\Ai;

use Stix\Inspect\Reference;

/**
 * Arma el prompt para explicar un plugin. No incluye nada variable (fechas,
 * rutas absolutas) para que la misma pregunta dé la misma clave de caché.
 */
final class PromptBuilder
{
    /** Cambiarlo invalida las explicaciones guardadas en caché. */
    public const string VERSION = '1';

    public static function system(): string
    {
        return <<<'PROMPT'
            Eres un experto en Neovim que le explica a una persona un plugin que ya tiene instalado en su configuración.

            Responde en español, para leer en una terminal: texto plano con títulos cortos en markdown y listas simples, sin tablas ni HTML. Unas 300 palabras como máximo.

            Usa estas secciones, en este orden:
            ## Qué hace
            Para qué sirve el plugin y qué problema resuelve, en 2 o 3 frases.
            ## Cómo lo usas tú
            Básate solo en los archivos de su configuración que se te muestran. Di qué opciones activa, qué atajos o comandos define y desde qué archivo. Si un archivo está marcado como "no se carga", acláralo: esa parte no tiene efecto hoy. Si no hay archivos o solo lo usa otro plugin, dilo así.
            ## Comandos y atajos útiles
            Los comandos o funciones más útiles del plugin, según el README. Indica cuáles ya tiene configurados.
            ## Sugerencias
            Una a tres ideas concretas para aprovecharlo mejor o problemas que ves en su configuración. Si no hay nada que sugerir, omite la sección.

            No inventes configuración que no aparezca en los archivos ni opciones que no estén en el README. Si algo no se puede saber con lo que tienes, dilo.
            PROMPT;
    }

    public static function user(ExplainRequest $request): string
    {
        $plugin = $request->plugin;
        $details = $request->details;
        $usage = $request->usage;

        $facts = [
            "Plugin: {$plugin->name}",
            "Categoría en su config: {$plugin->category}",
            'Repositorio: ' . ($plugin->url ?? 'desconocido'),
            'Versión: ' . ($plugin->version() ?? 'desconocida'),
            'Carga: ' . ($plugin->loading === 'opt' ? 'opcional (:packadd)' : 'al iniciar Neovim (pack/*/start)'),
            'Módulos Lua: ' . self::listOrNone($details->modules),
            'Comandos: ' . self::listOrNone(array_map(static fn (string $c): string => ":{$c}", $details->commands)),
            'Temas (colors/): ' . self::listOrNone($details->colorschemes),
            "Uso detectado: {$usage->kind->label()}",
        ];

        if ($usage->dependents !== []) {
            $facts[] = 'Lo requieren al cargarse: ' . implode(', ', $usage->dependents);
        }
        if ($usage->optionalDependents !== []) {
            $facts[] = 'Lo usan de forma opcional: ' . implode(', ', $usage->optionalDependents);
        }
        if ($usage->references !== []) {
            $facts[] = 'Referencias en su config: ' . implode('; ', array_map(
                static fn (Reference $ref): string => $ref->describe() . ' en ' . $ref->location() . ($ref->active ? '' : ' (no se carga)'),
                $usage->references,
            ));
        }

        $parts = ["<plugin>\n" . implode("\n", $facts) . "\n</plugin>"];

        foreach ($request->configFiles as $file => $config) {
            $state = $config['active'] ? 'se carga' : 'no se carga';
            $parts[] = "<archivo_config ruta=\"{$file}\" estado=\"{$state}\">\n{$config['content']}\n</archivo_config>";
        }

        $parts[] = $request->readme !== null
            ? "<readme>\n{$request->readme}\n</readme>"
            : '<readme>El plugin no tiene README.</readme>';

        $parts[] = "Explícame el plugin {$plugin->name}.";

        return implode("\n\n", $parts);
    }

    /**
     * @param list<string> $items
     */
    private static function listOrNone(array $items): string
    {
        return $items === [] ? 'ninguno' : implode(', ', $items);
    }
}
