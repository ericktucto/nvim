# stix: CLI PHP para administrar extensiones (git submodules)

## Contexto

Las extensiones de Neovim viven en `pack/<categoria>/start/<nombre>` como git submodules. Antes se agregaban de una en una con un script bash (`cli/nvim.sh add`). `stix` lo reemplaza con una CLI en PHP que:
- se llama como artisan de Laravel: `php stix [comando]` desde la raíz del repo nvim,
- agrega varias extensiones a la vez y las clona en paralelo,
- por ahora solo implementa `add`.

Decisiones tomadas:
- **Symfony Process** para la concurrencia.
- Código en **`cli/`** y entrada **`stix` en la raíz**.
- Entrada como **varios repos + `--category`**.
- Pruebas en **Pest**, separadas en **Unit/Feature**.

## Entorno

| Requisito | Necesario | Instalado |
|---|---|---|
| PHP | >= 8.4.1 (lo exige Symfony 8) | 8.5.11 ✅ |
| Composer | 2.x | 2.10.3 ✅ |
| git | >= 2.12 (`submodule absorbgitdirs`) | 2.55.0 ✅ |
| ext-pcntl | opcional (Ctrl+C limpio) | ✅ |

## Paquetes

- `symfony/console` **^8.1** (8.1.12): comandos, opciones, tabla resumen y autocompletado bash (`./stix completion bash`).
- `symfony/process` **^8.1** (8.1.12): lanza `git` sin bloquear (`start()` / `isRunning()`). Sobre esto se arma un pool con un límite de jobs. No necesita event loop ni extensiones.
- `anthropic-ai/sdk` **^1.18** (1.18.0) + `guzzlehttp/guzzle` **^7** (cliente PSR-18 que pide el SDK): solo para `show --ai`.
- dev: `pestphp/pest` **^5.3** (5.3.7). Trae `phpunit/phpunit` 13.4.7 como dependencia e incluye el plugin arch.
- dev: `phpstan/phpstan` **^2.1** (2.3.7), en nivel max sobre `src/` y `../stix`. Los tests quedan fuera porque los closures de Pest con `$this` no se pueden tipar.

Descartados: AMPHP (más conceptos para el mismo resultado, porque el trabajo son procesos externos) y spatie/fork (forkear PHP no aporta si solo lanzas git).

## Punto clave de diseño: qué se paraleliza

`git submodule add` **no puede correr en paralelo** en el mismo repo: todos escriben `.git/index.lock` y `.gitmodules`. Por eso el flujo tiene dos fases:

1. **Paralela (red, lo lento):** `git clone --quiet <url> <ruta>` por cada extensión, con un máximo de `--jobs` a la vez.
2. **Serial (rápida, local):** `git submodule add <url> <ruta>` sobre cada clon. Si la ruta ya es un repo, git lo registra sin volver a clonar. Al final, `git submodule absorbgitdirs` deja cada `.git` en `.git/modules/...`, igual que los submódulos existentes.

## Estructura

```
~/.config/nvim/
  stix                 # entrada estilo artisan: php stix … (ejecutable: ./stix …)
  cli/
    composer.json      # PSR-4 "Stix\\" => src/, "Stix\\Tests\\" => tests/; scripts test, test:unit, test:feature, analyse
    phpunit.xml.dist   # testsuites Unit y Feature (Pest lo usa)
    src/
      Command/AddCommand.php      # valida, orquesta las 2 fases y muestra el resumen; maneja Ctrl+C
      Command/PluginsCommand.php  # tabla por categoría, --json, --outdated (fetch en paralelo)
      Command/ShowCommand.php     # detalle de un plugin y dónde lo usas; --ai con un Explainer perezoso
      Command/DoctorCommand.php   # hallazgos por gravedad; exit 1 si hay errores
      Command/RemoveCommand.php   # avisa usos y riesgos, confirma y quita submódulo, gitdir y carpetas vacías
      Command/Concerns/ResolvesRoot.php # --root, --jobs y sugerencias, compartido por los 5 comandos
      Command/Outcome.php         # resultado de cada plugin en add/remove (fila de la tabla final)
      Plugin/PluginSpec.php       # readonly: url, category, name, path(), id()
      Plugin/SpecParser.php       # user/repo o URL → PluginSpec (+ file:// opcional para tests)
      Plugin/InstalledPlugin.php  # un plugin en pack/: estado, commit, fecha, version(), slug()
      Plugin/PluginStatus.php     # ok, commit distinto, sin inicializar, falta la carpeta, sin registrar
      Plugin/InvalidSpecException.php
      Inventory/Inventory.php     # escanea pack/ + .gitmodules + índice; find(), dirty(), orphanModules()
      Inventory/UpdateChecker.php # fetch en paralelo y cuenta commits/tags nuevos
      Inventory/UpdateStatus.php, Inventory/PluginNotFoundException.php
      Inspect/                    # solo lee archivos (sin git ni Symfony)
        PluginInspector.php       # README, licencia, módulos, comandos, ayuda, temas → PluginDetails
        ReadmeSummary.php, LicenseDetector.php, CommandFinder.php, LuaRequires.php
        ConfigAnalyzer.php        # qué archivos de tu config carga Neovim y qué referencian
        ModuleIndex.php           # a qué plugin (o a tu lua/) pertenece cada módulo
        UsageResolver.php         # Config, Dependency, Optional, Inactive, Theme, Runtime, NotAPlugin, None
        Analysis.php              # junta todo lo anterior
      Doctor/Doctor.php           # reglas puras → list<Finding> (Level: error, aviso, info)
      Ai/                         # único namespace que usa el SDK de Anthropic
        Explainer.php, ExplainRequest.php, ExplainerException.php
        PromptBuilder.php         # system en español (4 secciones) + datos, config y README
        ClaudeExplainer.php       # claude-haiku-5-5, streaming, effort low; errores de la API en español
        CachingExplainer.php      # caché en ~/.cache/stix/explain/<cat>-<nombre>-<hash>.md
      Git/Repository.php          # discover(), submodules(), gitlinks(), removeSubmodule(), behind(), …
      Git/GitException.php
      Concurrency/ProcessPool.php # cola de Process, máximo N corriendo, timeouts, stop() reentrante
      Support/Filesystem.php      # borrado recursivo (clones fallidos, plugins quitados) y de padres vacíos
    tests/
      Pest.php                    # grupos unit/feature y helpers stixAdd(), stixRun(), tree(), pluginFiles()
      Support/GitSandbox.php      # superproyecto + repos fixture en un tmp; install(), commitFixture(), writeConfig()
      Support/FakeExplainer.php   # Explainer falso: los tests nunca llaman a la API
      Unit/                       # una clase aislada, sin git ni el repo
        ArchTest.php              # strict_types, sin dd/dump, límites entre namespaces
        Plugin/, Command/, Concurrency/, Support/
        Inspect/                  # README, licencias, require, comandos, análisis de una config de ejemplo
        Doctor/DoctorTest.php, Ai/AiTest.php
      Feature/                    # la app de punta a punta: git real, el comando o el binario
        AddCommandTest.php, RemoveCommandTest.php, PluginsCommandTest.php, ShowCommandTest.php, DoctorCommandTest.php
        InventoryTest.php         # los 5 estados con submódulos reales
        Git/RepositoryTest.php
        StixBinaryTest.php        # ejecuta `php stix …` de verdad
```

## Comportamiento de `stix add`

```
php stix add <repo>... --category=<cat> [--name=<n>] [--jobs=N] [--root=<dir>]
```

- `<repo>`: `user/repo` → `https://github.com/user/repo.git`, o una URL https de github/gitlab.
- `--category` (`-c`) es obligatoria. `category` y `name` se validan con `^[A-Za-z0-9._-]+$` (sin `.` ni `..`).
- `--name` solo vale con un único repo. Si no se da, el nombre es el basename del repo sin `.git`.
- `--jobs` (`-j`): por defecto `git config submodule.fetchJobs`; si no existe, 4. Nunca supera la cantidad de repos.
- `--root`: por defecto, la carpeta donde está `stix`. Sirve sobre todo para los tests.

**Validación previa (antes de clonar nada):** repo inválido, repetido en los argumentos, URL ya registrada en `.gitmodules`, carpeta existente o restos en `.git/modules/<ruta>`. Lo inválido se reporta y se salta, y el resto continúa.

**Salida:** progreso `[n/total]` por clon y una tabla resumen. El exit code es 0 si todo salió bien, 1 si algo falló y 2 si la entrada es inválida.

**Limpieza:** se borra la carpeta de un clon que falla (y sus padres vacíos). Con Ctrl+C se detiene el pool y se borran los clones sin registrar.

## `stix remove`

```
php stix remove <plugin>... [--force]          # alias: rm; <plugin> = nombre o categoría/nombre
```

1. **Resolver:** cada argumento con `Inventory::find` (repetidos cuentan una vez). Si alguno no existe o es ambiguo, no se borra nada.
2. **Plan:** por cada plugin muestra
   - **✗ bloqueos**, lo que se perdería para siempre: archivos con cambios sin commitear dentro del plugin, o un clon sin registrar y sin remoto;
   - **! avisos:** referencias de tu config que dejan de funcionar (las que solo resuelve algún plugin que se quita) y plugins que se quedan y lo requieren al cargarse.
3. **Confirmación:** con bloqueos y sin `--force`, sale con error sin preguntar. Sin terminal interactiva exige `--force`. Si no, pregunta (por defecto no).
4. **Borrado, en serie:**
   - registrado: `git rm -f` (índice, carpeta y `.gitmodules`; queda en el índice para el commit). Si el gitlink ya no estaba en el índice, quita la sección de `.gitmodules` a mano. Luego quita la sección `submodule.<nombre>` de `.git/config`. El nombre sale de `.gitmodules`, no se asume igual a la ruta;
   - clon sin registrar: borra la carpeta (y su gitlink si quedó en el índice);
   - en los dos casos borra el gitdir en `.git/modules/<nombre>` y las carpetas que quedan vacías (`pack/<cat>/start`, `pack/<cat>`, y sus equivalentes en `.git/modules`).
5. **Resumen:** tabla ✓/✗ y la lista de referencias que quedan en tu config (✗ las activas, i las que no se cargan). Exit 1 si algún plugin falla.

## `stix plugins`, `show` y `doctor`

```
php stix plugins [-c <cat>] [--json] [--outdated [-j N]]
php stix show <plugin> [--ai [--refresh]]      # <plugin> = nombre o categoría/nombre
php stix doctor
```

- **Uso en tu config:** análisis estático que sigue las reglas de carga de Neovim. Las raíces son `init.lua`/`init.vim` y `plugin/`, `after/`, `ftplugin/`, `ftdetect/`, `syntax/`, `indent/`, `colors/` y `autoload/`. Desde ahí sigue los `require` a `lua/…`. `lsp/<name>.lua` solo cuenta si un archivo activo llama a `vim.lsp.enable("<name>")`. También ve `:Comando`, `<cmd>Comando` y `vim.cmd.X`, y `colorscheme X`.
- **Dependencias entre plugins:** los `require` dentro de cada plugin. Con `pcall` o dentro de una función cuentan como opcionales.
- **Módulos faltantes:**
  - en un archivo activo, de nivel superior → error;
  - dentro de una función o con `pcall` → aviso;
  - en un archivo que no se carga → info;
  - si es de tu propio `lua/` (p. ej. `stixcode.x`), dice qué archivo falta.
- **`--outdated`:** `git fetch --tags origin` en paralelo, con timeout de 120 s y sin preguntar credenciales. Después cuenta `HEAD..origin/HEAD` y busca el tag de versión más alto que HEAD no contiene. Los tags que se mueven, como `stable` o `nightly`, no cuentan. Exit 1 si algún fetch falla.
- **`--ai`:** `claude-haiku-5-5` con streaming y `effort: low`. Recibe los metadatos, el README completo y tus archivos de config que referencian el plugin. Credenciales: `ant auth login`, o `ANTHROPIC_API_KEY`. La respuesta se guarda en caché con la clave modelo + prompt; `--refresh` la ignora.

## Cómo probar

```sh
composer -d cli test           # 238 tests: 181 Unit + 57 Feature
composer -d cli test:unit
composer -d cli test:feature
composer -d cli analyse        # PHPStan nivel max
```

Prueba manual con red, sin tocar el repo real: `git clone ~/.config/nvim <tmp>/copia` y luego `php stix add folke/which-key.nvim stevearc/oil.nvim -c test --root=<tmp>/copia`.

## Estado (2026-11-29)

- [x] `php stix add`: varios repos, `--category`, `--name`, `--jobs` y `--root`.
- [x] Clonado en paralelo, registro en serie y `absorbgitdirs`.
- [x] Validación previa y limpieza de clones fallidos o cancelados (Ctrl+C).
- [x] Entrada `stix` en la raíz, estilo artisan. Se eliminó `cli/bin/`.
- [x] Pest con Unit/Feature: 100 tests. PHPStan en nivel max sin errores.
- [x] Scripts bash borrados (salvo `rm-submodule.sh`, hasta que existiera `stix remove`).

## Estado (2026-12-07)

- [x] `php stix plugins` (+ `--json`, `-c`, `--outdated`), `php stix show <plugin>` (+ `--ai`) y `php stix doctor`.
- [x] Pest: 238 tests. PHPStan en nivel max sin errores (`--memory-limit=1G`; PHPUnit también usa 1G porque los arch tests analizan el SDK).

## Estado (2026-12-08)

- [x] `php stix remove` (+ alias `rm`, `--force`): reemplaza a `rm-submodule.sh`, que se borró.
- [x] Pest: 252 tests. PHPStan en nivel max sin errores.

## Próximos pasos

- `doctor`: detectar comandos de plugins que no están instalados (hoy solo ve `require`).
- `stix update [--jobs]`: `git submodule update --remote --jobs N`, o un pool propio para mostrar progreso.
