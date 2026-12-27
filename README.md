# Webrium Console

A command-line toolkit for the [Webrium](https://github.com/webrium) PHP framework. Provides commands for scaffolding files, managing databases, inspecting logs, and installing plugins.

## Requirements

- PHP 8.1+
- Symfony Console 6.4+

## Installation

```bash
composer require webrium/console
```

---

## Available Commands

| Command | Description |
|---|---|
| `init` | Create the project directory structure |
| `make:model` | Generate a model file |
| `make:controller` | Generate a controller file |
| `make:route` | Generate a route file |
| `make:migration` | Generate a database migration file |
| `make:seeder` | Generate a database seeder file |
| `migrate` | Run, roll back, or inspect database migrations |
| `db:seed` | Run database seeders |
| `call` | Call a method on a controller or model |
| `db` | Manage databases |
| `table` | Manage database tables and execute SQL files |
| `log` | Manage log files |
| `plugin:install` | Install a plugin |
| `plugin:update` | Update an installed plugin |
| `plugin:remove` | Remove an installed plugin |
| `plugin:list` | List installed plugins |
| `plugin:info` | Preview a plugin without installing |
| `plugin:new` | Create a plugin authoring definition |
| `plugin:export` | Export a distributable plugin package |
| `plugin:config:compile` | Compile the plugin registry with project overrides |
| `plugin:files:split` / `plugin:files:merge` | Store plugin file lists in separate files, or back inline |

---

## `init`

Creates all standard Webrium project directories.

```bash
php webrium init
```

---

## `make:model`

Generates a model file in the models directory. Without `--table`, creates a simple model. With `--table`, creates a database-connected model.

```bash
php webrium make:model <Name> [--table=<table>] [--no-plural] [--force]
```

| Argument / Option | Description |
|---|---|
| `Name` | Model class name (e.g. `User`) |
| `--table, -t` | Database table name. If omitted, the name is auto-converted to snake_case and pluralized |
| `--no-plural` | Prevent automatic pluralization of the table name |
| `--force, -f` | Overwrite if the file already exists |

```bash
# DB model with explicit table name
php webrium make:model User --table=users

# DB model — table name auto-generated as "users"
php webrium make:model User -t

# Simple model (no DB)
php webrium make:model UserHelper

# DB model — table stays "status" instead of "statuses"
php webrium make:model Status -t --no-plural
```

---

## `make:controller`

Generates a controller file in the controllers directory. Automatically appends `Controller` to the name if not already present.

```bash
php webrium make:controller <Name> [--namespace=<Namespace>] [--force]
```

| Argument / Option | Description |
|---|---|
| `Name` | Controller name (e.g. `User` → `UserController`) |
| `--namespace` | Custom namespace (default: `App\Controllers`) |
| `--force, -f` | Overwrite if the file already exists |

```bash
php webrium make:controller User
php webrium make:controller Admin --namespace="App\Controllers\Admin"
```

---

## `make:route`

Generates a route file in the routes directory.

```bash
php webrium make:route <Name> [--force]
```

| Argument / Option | Description |
|---|---|
| `Name` | Route file name (e.g. `Api` → `Api.php`) |
| `--force, -f` | Overwrite if the file already exists |

```bash
php webrium make:route Api
php webrium make:route Web --force
```

---

## `make:migration`

Generates a timestamped migration file in `database/migrations`. Builds on top of [`webrium/foxdb`](https://github.com/webrium/foxdb)'s migration system (`Foxdb\Migrations\Migration`, `Schema`, `Blueprint`).

```bash
php webrium make:migration <name> [--table=<table>] [--force]
```

| Argument / Option | Description |
|---|---|
| `name` | Migration name, e.g. `create_posts_table` or `add_status_to_posts_table` |
| `--table, -t` | Explicit table name. If omitted, it's inferred from the migration name |
| `--force, -f` | Allow generating another migration with the same descriptive name |

The generated stub depends on the naming convention used:

- **`create_..._table`** → uses the *create* stub, with `Schema::create()` already wired up and a ready-to-run `id()` + `timestamps()` example.
- **`add_..._to_..._table`** / **`remove_..._from_..._table`** → uses the *update* stub, with an empty `Schema::table()` block in both `up()` and `down()` for you to fill in.
- Anything else falls back to the *create* stub.

In every case the table name is inferred automatically from the migration name, unless `--table` is given explicitly.

```bash
# Create stub — Schema::create('posts', ...) is pre-filled
php webrium make:migration create_posts_table

# Update stub — Schema::table('posts', ...) with an empty body
php webrium make:migration add_status_to_posts_table
php webrium make:migration remove_legacy_id_from_posts_table

# Explicit table name, useful when the migration name doesn't follow either convention
php webrium make:migration setup_indexes --table=posts

# Allow a duplicate descriptive name (creates a second, separately timestamped file)
php webrium make:migration create_posts_table --force
```

---

## `migrate`

Runs database migrations from `database/migrations` using [`webrium/foxdb`](https://github.com/webrium/foxdb)'s `Migrator`. Tracks applied migrations in a `migrations` table, batched the same way per run so a whole batch can be rolled back together.

```bash
php webrium migrate [<action>] [--step=<n>] [--connection=<name>] [--force]
```

| Action | Description |
|---|---|
| `run` *(default)* | Apply all pending migrations |
| `rollback` | Roll back the last batch (or `--step` migrations) |
| `reset` | Roll back every migration that has been run |
| `refresh` | Roll back everything, then run all migrations again |
| `status` | Show which migrations have run, and in which batch |

| Option | Description |
|---|---|
| `--step` | Limit `run`/`rollback` to a specific number of migrations |
| `--connection, -c` | Run against a named connection instead of the default one |
| `--seed` | After a successful `run` or `refresh`, also run every seeder in `database/seeders` |
| `--force, -f` | Skip the confirmation prompt for `reset`/`refresh` |

```bash
# Apply all pending migrations
php webrium migrate
php webrium migrate run

# Show migration status
php webrium migrate status

# Roll back the most recent batch
php webrium migrate rollback

# Roll back only the last 2 migrations
php webrium migrate rollback --step=2

# Roll back everything, with confirmation
php webrium migrate reset

# Roll back everything, skipping the confirmation prompt
php webrium migrate reset --force

# Roll back and re-run all migrations
php webrium migrate refresh --force

# Run against a non-default connection
php webrium migrate --connection=secondary

# Apply pending migrations, then run all seeders
php webrium migrate --seed

# Reset, re-run, and re-seed in one command
php webrium migrate refresh --seed --force
```

Each migration runs inside its own database transaction. If a migration fails, `migrate` stops and reports it — earlier migrations in the same run stay applied, matching the underlying `Migrator::run()` behavior.

---

## `make:seeder`

Generates a seeder class in `database/seeders`. Seeders populate the database with default or test data (admin users, lookup tables, categories, etc.) and are built on top of [`webrium/foxdb`](https://github.com/webrium/foxdb)'s `Foxdb\Seeders\Seeder` base class.

```bash
php webrium make:seeder <Name> [--force]
```

| Argument / Option | Description |
|---|---|
| `Name` | Seeder class name (e.g. `UsersSeeder`). Auto-converted to PascalCase if given in snake_case |
| `--force, -f` | Overwrite if the file already exists |

```bash
php webrium make:seeder UsersSeeder
php webrium make:seeder roles_seeder        # generated as RolesSeeder.php
php webrium make:seeder UsersSeeder --force
```

The generated stub looks like:

```php
<?php

use Foxdb\DB;
use Foxdb\Seeders\Seeder;

class UsersSeeder extends Seeder
{
    public function run(): void
    {
        // DB::table('users')->insert([
        //     'name'  => 'Admin',
        //     'email' => 'admin@example.com',
        // ]);

        // To call other seeders:
        // $this->call(RolesSeeder::class);
    }
}
```

Inside a seeder you can chain to other seeders with `$this->call(...)`, which accepts a class name or an array of class names. This is the recommended way to build a master seeder that orchestrates the others.

---

## `db:seed`

Runs database seeders from `database/seeders` using [`webrium/foxdb`](https://github.com/webrium/foxdb)'s `SeederRunner`. Unlike migrations, seeders are **not tracked** — every invocation runs them fresh, so they should be written to be idempotent if you intend to run them more than once.

```bash
php webrium db:seed [<class>] [--connection=<name>] [--no-transaction] [--force]
```

| Argument / Option | Description |
|---|---|
| `class` | Optional. Class or file name of a single seeder to run. If omitted, every seeder in `database/seeders` is executed in alphabetical order |
| `--connection, -c` | Run against a named connection instead of the default one |
| `--no-transaction` | Do not wrap each seeder in a transaction (use when seeders contain DDL or are intentionally non-atomic) |
| `--force, -f` | Skip the production confirmation prompt (relevant only when `APP_ENV=production`) |

```bash
# Run every seeder in database/seeders
php webrium db:seed

# Run a single seeder by file name
php webrium db:seed UsersSeeder

# Run a single seeder by fully qualified class name
php webrium db:seed "App\\Seeders\\UsersSeeder"

# Use a non-default connection
php webrium db:seed --connection=secondary

# Disable the per-seeder transaction
php webrium db:seed --no-transaction

# Run in production without an interactive prompt
APP_ENV=production php webrium db:seed --force
```

Each seeder runs inside its own transaction by default, so a failure mid-seed rolls back any inserts from that seeder. If a seeder fails, `db:seed` stops and reports it — seeders that already completed remain applied.

When `APP_ENV` is set to `production` (or `prod`), `db:seed` asks for confirmation before running. Pass `--force` to bypass the prompt in automated environments.

---

## `call`

Calls a method on a controller or model class directly from the terminal.

```bash
php webrium call <Class@Method> [--params=<JSON>] [--model] [--namespace=<Namespace>]
```

| Argument / Option | Description |
|---|---|
| `Class@Method` | Class and method name (e.g. `UserController@index`) |
| `--params, -p` | JSON array of arguments passed to the method (default: `[]`) |
| `--model, -m` | Target a model instead of a controller |
| `--namespace` | Custom namespace (default: `App\Controllers` or `App\Models`) |

```bash
php webrium call UserController@index
php webrium call UserController@find --params='[42]'
php webrium call User@active --model
php webrium call Report@generate --params='["2024-01", true]' --namespace="App\Services"
```

---

## `db`

Manages databases.

```bash
php webrium db <action> [<name>] [--use=<database>] [--force]
```

| Action | Description |
|---|---|
| `list` | List all databases |
| `tables` | List tables in a database |
| `create` | Create a new database |
| `drop` | Delete a database (prompts for confirmation) |

| Option | Description |
|---|---|
| `--use, -u` | Specify a database for the `tables` action |
| `--force, -f` | Skip confirmation prompt when dropping |

```bash
php webrium db list
php webrium db tables --use=my_database
php webrium db create my_database
php webrium db drop my_database
php webrium db drop my_database --force
```

---

## `table`

Inspects and manages individual tables, and can also execute SQL files against a database.

```bash
php webrium table <action> <table_name> [--use=<database>] [--force]
```

| Action | Description |
|---|---|
| `info` | Show table information |
| `columns` | Show column details (name, type, nullable, key, default, extra) |
| `drop` | Delete the table (prompts for confirmation) |
| `truncate` | Remove all rows from the table (prompts for confirmation) |
| `rename` | Rename an existing table |
| `copy` | Copy table structure to a new table |
| `exists` | Check whether a table exists |
| `count` | Count rows in a table |
| `run` | Execute a SQL file (`<table_name>` is treated as a file path) |

| Option | Description |
|---|---|
| `--use, -u` | Specify a database |
| `--force, -f` | Skip confirmation prompts for destructive actions |

```bash
php webrium table info users
php webrium table columns orders --use=shop_db
php webrium table drop sessions
php webrium table drop sessions --force
php webrium table rename old_table new_table
php webrium table copy products products_backup
php webrium table exists users
php webrium table count orders
php webrium table run sql/setup_tables.sql --use=shop_db
```

---

## `log`

Manages Webrium log files stored in the logs directory.

```bash
php webrium log <action> [<name>]
```

| Action | Description |
|---|---|
| `list` | List all log files |
| `latest` | Display the most recent log file |
| `file <name>` | Display a specific log file by name |
| `clear` | Delete all log files |

```bash
php webrium log list
php webrium log latest
php webrium log file 2024-01-15.log
php webrium log clear
```

---

## Commands from Composer packages

Installed packages can add their own commands. After `composer require`, the commands show up in
`php webrium list` without editing anything in your project.

A package announces its commands in its own `composer.json`, under `extra.webrium.commands`. Each
entry is a class name, given as a string or a list of strings, and is one of:

- A `Symfony\Component\Console\Command\Command` subclass whose constructor takes no required
  arguments. It is instantiated and registered.
- A class with a public static `commands()` method returning an iterable of `Command` instances.
  Use this when a package has several commands.

```json
{
    "extra": {
        "webrium": {
            "commands": ["Vendor\\Package\\Console\\Commands"]
        }
    }
}
```

```php
namespace Vendor\Package\Console;

final class Commands
{
    public static function commands(): array
    {
        return [new FirstCommand(), new SecondCommand()];
    }
}
```

The commands are found in `vendor/composer/installed.json`, so a newly installed package works on
the next run. Discovery never stops the console:

- **Broken entries are skipped:** a class that cannot be loaded, is not a command, or returns the
  wrong type is skipped with a warning on STDERR.
- **Existing commands are never replaced:** a package command whose name is already registered is
  skipped with a warning. A package cannot override a built-in command.

Discovery is done by the `webrium` script. A project that copied the script before this feature
existed must update its copy from this package, or add the same call before `$application->run()`:

```php
foreach (\Webrium\Console\CommandDiscovery::register($application, __DIR__ . '/vendor') as $warning) {
    fwrite(STDERR, "Warning: {$warning}" . PHP_EOL);
}
```

---

## Plugin System

Webrium Console includes a full plugin system for installing and managing distributable components.

```bash
php webrium plugin:install <source> [--force] [--dry-run] [--no-backup]
php webrium plugin:update  <source> [--force] [--no-backup]
php webrium plugin:remove  <name>   [--no-backup] [--keep-files]
php webrium plugin:list
php webrium plugin:info    <source>
php webrium plugin:new     <name> [--force]
php webrium plugin:export  <name> <version> [--dry-run] [--force]
php webrium plugin:config:compile [--dry-run]
```

The `source` argument accepts a local `.zip` file path or an `https://` URL:

```bash
php webrium plugin:install ./my-plugin.zip
php webrium plugin:install https://example.com/releases/my-plugin.zip
php webrium plugin:install https://github.com/user/repo/releases/download/v1.0.0/plugin.zip
```

When `plugin:update` succeeds, package-owned fields (`name`, `version`,
`description`, `author`, `hash`, `files`, `npm`, and `meta`) are refreshed from the new
package. Project/runtime fields (`status`, `active`, and `installed_at`) and
unknown extension fields are preserved. The plugin also remains in its existing
registry position. Backups preserve project-relative paths so files with the
same basename do not overwrite one another.
### npm packages of a plugin's frontend

A plugin whose frontend imports an npm package declares it in its definition, next to `require`:

```json
{
  "name": "insight",
  "require": { "webrium": ">=1.0.0" },
  "npm": { "rrweb-player": "^2.0.0" }
}
```

`plugin:export` copies `npm` into `plugin.json`. `plugin:install` and `plugin:update` add the packages the
project does not list yet to `dependencies` in the project's `package.json` (sorted, the file's own indentation
kept) and print what they did; they never run `npm`, so run `npm install` and then the frontend build afterwards.

- A package the project already lists (in any dependency section) is kept as it is, whatever its range.
- Only version ranges and dist-tags are accepted: no URL, git, file or path specifiers (the value is rejected and
  nothing is installed).
- A project without a valid `package.json` is not an error: the packages are only listed as a warning.
- The registry entry records `npm` (what the plugin declares) and `npm_added` (what it put into `package.json`).
  `plugin:remove`, and `plugin:update` for packages the new version no longer declares, take out only the
  `npm_added` ones that no other installed plugin declares; a package another plugin still declares stays and
  passes to that plugin.
- `plugin:install --dry-run` and `plugin:info` list the packages without writing anything.

### Files stay inside the project

- A `subpath` with a `..` segment is refused by `plugin:install`, `plugin:update` and `plugin:info`, and nothing
  is written. This includes values that would still end up inside the project, such as `Plugins/../Shop`.
- A destination that leaves the project through a symbolic link is refused too.
- `plugin:update` and `plugin:remove` leave recorded files outside the project untouched and print a warning.

### Plugin paths and a separate authoring repository

By default, `plugin:new` reads and writes definitions under
`storage/app/plugins/definitions`, and `plugin:export` writes packages under
`storage/app/plugins/dist`. The installed registry, optional project overrides,
compiled output, and backups also use their conventional project paths.

Every path can be configured independently in `.webrium.conf.json`. Paths must
be relative to the project root and may not escape it:

```json
{
  "console": {
    "plugins": {
      "registry": "storage/app/plugins/plugins.json",
      "overrides": "storage/app/plugins/plugins.overrides.json",
      "compiled": "storage/framework/cache/plugins.compiled.json",
      "definitions": "org-plugins/definitions",
      "dist": "org-plugins/dist",
      "backups": "storage/app/plugins/backups"
    }
  }
}
```

This keeps project-owned registry and override files in the project repository,
while definitions and distributable packages can live in a dedicated authoring
repository:

```bash
php webrium plugin:new admin-panel
php webrium plugin:export admin-panel 1.2.0 --dry-run
php webrium plugin:export admin-panel 1.2.0
```

`console.plugins` is the only configuration source for plugin-system paths.
Projects without this configuration retain the original default paths.

#### Several authoring sources

The `definitions` and `dist` pair above is one *source*. A project can have
several, for example the shared authoring repository plus plugins that belong to
this one site and are tracked in its own repository. List them under `sources`
instead of the single pair:

```json
{
  "console": {
    "plugins": {
      "sources": [
        { "name": "shared", "definitions": "storage/app/org-plugins/definitions", "dist": "storage/app/org-plugins/dist" },
        { "name": "site", "definitions": "plugins/definitions", "dist": "plugins/dist" }
      ]
    }
  }
}
```

- `definitions` and `dist` are required in each entry. `name` is optional
  (letters, numbers, `-` and `_`); an unnamed entry is called `source-1`,
  `source-2`, and so on by position. Names must be unique.
- Use either `sources` or the single `definitions`/`dist` pair, not both. The
  single pair keeps working unchanged and is one source called `default`.
- All paths must resolve to distinct locations inside the project.
- `plugin:export` finds the definition in whichever source holds it and writes
  the archive to that source's `dist`. A name present in more than one source is
  refused.
- `plugin:new` creates the definition in the first source, or in the one named
  by `--source`: `php webrium plugin:new my-site-theme --source=site`. It refuses
  a name that already exists in another source.
- `plugin:install`, `plugin:update` and the other commands take an archive path
  or URL, so they are not affected.

### Project overrides and compiled configuration

`plugins.json` is the registry managed by plugin lifecycle commands.
`plugins.overrides.json` is an optional, project-owned customization layer. Its
`plugins` object is keyed by installed plugin name:

```json
{
  "plugins": {
    "cms": {
      "status": "active",
      "meta": {
        "widgets": {
          "support": {
            "active": false
          }
        }
      }
    }
  }
}
```

Compile and validate the effective registry after changing either source:

```bash
php webrium plugin:config:compile
php webrium plugin:config:compile --dry-run
```

JSON objects merge recursively. Numeric arrays are replaced in full, never
merged by index. Package-owned fields such as `version`, `files`, and `hash`
cannot be overridden. An unknown plugin name or invalid override fails without
replacing the last valid compiled file. Registry changes made by install,
update, or remove invalidate the compiled file so stale output is not consumed.
The compiled file is derived cache data and should not be committed.

For full documentation on creating and distributing plugins, see the **[Plugin System Wiki](https://github.com/webrium/console/wiki/webrium-plugin-system)**.

---

### Where the installed file list is stored

Every registry entry records the files the plugin installed (used by `plugin:update`, `plugin:remove` and export tooling, not at runtime). By default the list sits inline in `plugins.json` as `files`. For projects with many plugins, that list is most of the registry, and the registry is read on every request, so it can instead be kept in one small JSON file per plugin, referenced by `files_path`:

```json
{ "name": "cms", "version": "1.0.0", "files_path": "storage/app/plugins/files/cms.json", "meta": {} }
```

Choose what new installs and updates write in `.webrium.conf.json`:

```json
{ "console": { "files_storage": "split" } }
```

`"inline"` (the default) keeps the current layout; `"split"` writes `storage/app/plugins/files/{name}.json` (change the directory with `console.plugins.files`). An entry has either `files` or `files_path`, never both, and both layouts can coexist in one registry. An update rewrites the entry in whichever layout is configured, so plugins migrate as they are updated.

| Command | Effect |
| --- | --- |
| `plugin:files:split [--dry-run]` | Move every inline `files` list into its own file |
| `plugin:files:merge [--dry-run]` | Move every `files_path` list back inline |

Notes:

- `plugin:update` and `plugin:remove` stop with an error if a `files_path` file is missing, instead of acting on an empty list (`plugin:remove --keep-files` still works).
- `plugin:config:compile` writes the complete view: it inlines each `files_path` list as `files` in the compiled file, so build tooling that reads `files` from the compiled registry keeps working. A missing list file fails the compile.
- A `files_path` must be a project-relative `.json` path without `..`.
- Register `PluginFilesSplit` and `PluginFilesMerge` in your project's `webrium` entry script, like the other plugin commands.

## License

MIT
