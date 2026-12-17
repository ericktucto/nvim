# This is my setup to NeoVim

Please read this document to install my configuration. You could read my
[TODO.md](TODO.md) file too.

# Dependencies
- Composer v2
- PHP v8.4 or more (8.4.1+, required by the `stix` CLI)
- git

# Managing plugins (`stix`)
Plugins live in `pack/<category>/start/<name>` as git submodules. The `stix`
CLI adds them, cloning several in parallel. Like Laravel's `artisan`, run it
from the repo root (its code lives in `cli/`):

```sh
composer install -d cli                     # once
php stix list
php stix add folke/flash.nvim --category=core
php stix add user/a user/b -c widgets -j 8
php stix add --help
```

Then review with `git status` and commit. Bash completion works with `./stix`
(the file is executable): `eval "$(./stix completion bash)"`.

## Removing plugins
```sh
php stix remove windsurf                 # by name or category/name; asks first
php stix remove ai/windsurf core/foo -f  # several at once; --force skips the question
```

Before deleting it lists where your config still uses each plugin and which
plugins need it. It removes the submodule (index, folder, `.gitmodules`), its
`.git/config` section, its gitdir in `.git/modules` and the empty category
folders, leaving the change staged. Without `--force` it refuses to delete
uncommitted changes inside a plugin or a clone with no remote. Afterwards it
lists the references left in your config.

## Inspecting installed plugins
```sh
php stix plugins                  # table per category: version, date, status, description
php stix plugins -c core --json   # one category, as JSON
php stix plugins --outdated       # git fetch in each plugin (parallel), shows new commits/tags
php stix show gitsigns            # details: repo, license, modules, commands, :help, where you use it
php stix show core/gitsigns --ai  # + an explanation in Spanish by Claude Haiku
php stix doctor                   # problems, grouped as errors / warnings / info; exit 1 on errors
```

- The description comes from the plugin's README (first paragraph of prose).
- "Where you use it" follows Neovim's load rules: `init.lua`, `plugin/`, `after/`,
  `ftplugin/`, … plus everything they `require`, and `lsp/<name>.lua` only when
  `vim.lsp.enable("<name>")` is called. References in files that never load are
  marked as such.
- `--outdated` only updates the remote refs inside `.git/modules/…`; it never
  checks out or changes a plugin.
- `--ai` sends the README and the config files that reference the plugin to the
  Claude API (`claude-haiku-5-5`). It needs credentials:
  `ant auth login` (browser sign-in to a Claude Console account) or
  `ANTHROPIC_API_KEY`. Each explanation costs a fraction of a cent and is cached
  in `${XDG_CACHE_HOME:-~/.cache}/stix/explain/`; `--refresh` regenerates it.
  The other commands never call the API.

## Tests (Pest)
```sh
composer -d cli test           # everything
composer -d cli test:unit      # tests/Unit: one class in isolation
composer -d cli test:feature   # tests/Feature: real git, the command, the binary
composer -d cli analyse        # PHPStan, level max
```
