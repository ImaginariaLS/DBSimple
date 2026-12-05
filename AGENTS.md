# AGENTS.md — DBSimple (imaginaria/dbsimple)

Technical reference for the agent. Work with this package without reading the whole repository.

## Overview

- Repository: `/var/www.imaginaria/Core.DBSimple/`
- Package: `imaginaria/dbsimple`, type `library`, license `LGPL-2.1-or-later`.
- Purpose: namespace port of DbSimple — a small SQL abstraction layer with placeholders, query transforms, caching and three adapters.
- Latest commit: `0ca5257 1.3.0` (2026-12-05). No git tags, no `version` field in `composer.json`.
- The working tree is **ahead of HEAD**: the current uncommitted changes are the PHP 8.2 hardening pass (Dblib removal, error handling, tests, CI). See “History”.
- Not a `karelwintersky/arris.*` package, so it has no row in `~/.config/opencode/AGENTS.md`. It is consumed by Imaginaria projects.
- PHP `>= 8.2`.

## composer.json (facts)

- `autoload` PSR-4: `DbSimple\ → src/`
- `autoload-dev` PSR-4: `DbSimple\Tests\ → tests/`
- `require`: only `php >=8.2`
- `require-dev`: `phpunit/phpunit ^11.5`, `phpstan/phpstan ^2.0`
- `suggest`: `ext-pdo`, `ext-pdo_mysql`, `ext-pdo_sqlite`, `ext-mysqli`
- `scripts`: `composer test` → `phpunit`; `composer phpstan` → `phpstan analyse --no-progress --memory-limit=512M`
- No `repositories` block. `composer.lock` is present locally but gitignored (library policy).
- `composer validate --strict` passes.

## Structure

```
src/
  Generic.php                    # factory, DSN parser, adapter aliases
  Database.php                   # abstract base: queries, placeholders, transforms, cache, errors
  DatabaseInterface.php          # public database contract
  Connect.php                    # lazy connection wrapper (legacy helper)
  LastError.php                  # error state + smart backtrace
  SubQuery.php                   # subquery result of subquery()
  CacherImpl.php                 # callable → cache backend adapter
  AdapterInterface.php           # empty marker interface
  BlobInterface.php              # read/write/close/length
  Exception/
    DatabaseException.php        # thrown by Connect default error handler
  Adapter/
    Mysqli.php                   # ext-mysqli; BLOB support
    Mypdo.php                    # PDO MySQL
    Litepdo.php                  # PDO SQLite; createFunction/createAggregate
    MysqliBlob.php               # in-memory BLOB for Mysqli
    MysqlBlob.php                # legacy, unused copy of MysqliBlob (kept for BC)
tests/
  GenericTest.php                # DSN parsing, aliases, unknown schemes
  LitepdoTest.php                # SQLite: CRUD, placeholders, cache, errors, transactions
  ConnectTest.php                # lazy wrapper, init queries, error handlers, @ suppression
  MysqliTest.php                 # MySQL integration (skipped without DBSIMPLE_MYSQL_*)
  MypdoTest.php                  # MySQL/PDO integration (skipped without DBSIMPLE_MYSQL_*)
  Support/MySqlTestCase.php      # shared MySQL setup/teardown + env DSN builder
phpunit.xml                      # failOnDeprecation/Notice/Warning
phpstan.neon                     # level 5, paths src, treatPhpDocTypesAsCertain=false
.github/workflows/ci.yml         # PHP 8.2/8.3/8.4 + MariaDB 11.4 service
README.md, LICENSE
```

## Key classes and public API

### `DbSimple\Generic` (factory)

All methods static:

- `connect($dsn): Database|null` — parse DSN, instantiate adapter, apply `prefix`/`ident_prefix`, set cache prefix. Returns `null` for an empty/unparsable DSN; throws `\InvalidArgumentException` for an unknown scheme.
- `getAdapterClass($scheme): string` — aliases: `mysql`/`mariadb` → `Mysqli`, `sqlite`/`sqlite3` → `Litepdo`.
- `parseDSN($dsn): array|null` — URL DSN, PDO-style DSN, socket DSN, or array DSN; adds a `dsn` key.
- `parseDsnPdo($str): array` — parses `host=...;dbname=...;charset=...` and normalizes `unix_socket`→`socket`, `dbname`/`file`→`path`, `charset`→`enc`.

### `DbSimple\Database` (abstract base)

Extends `LastError`, implements `DatabaseInterface`.

Public methods:

- `blob($blob_id = null)` — new BLOB object; only `Mysqli` actually supports it.
- `transaction($mode = null)`, `commit()`, `rollback()`
- `select($query)` — extra args via `func_get_args()`
- `selectPage(&$total, $query)` — extra args; total is written by reference
- `selectRow()`, `selectCol()`, `selectCell()`, `query()` — all args via `func_get_args()`
- `escape($s, $isIdent = false)` — quote value/identifier; `int`/`float` are returned as-is
- `subquery()` — expand placeholders without a connection, returns `SubQuery`
- `setLogger($logger)`, `setCacher($cacher = null)`, `setIdentPrefix($prx)`, `setCachePrefix($prx)`
- `setClassName($name)` — next query returns objects of `$name`
- `getStatistics(): array` — `['time' => float, 'count' => int]`
- `getDsnParsed()`
- `_query($query, &$total)` and `_fieldList2Count($fields)` are public but internal.

Public properties: `$attributes` (last query attributes), `$_lastQuery`, inherited `$error`, `$errmsg`.

Supported placeholders (implemented in `Database`):

| Placeholder | Meaning |
|---|---|
| `?` | quoted scalar |
| `?d` | integer |
| `?f` | float (comma → dot) |
| `?n` | `NULL` / integer |
| `?a` | array / multi-insert |
| `?&` | associative array joined with **OR** |
| `?|` | associative array joined with **AND** |
| `?#` | identifier/identifier list |
| `?_` | identifier prefix |
| `?s` | `SubQuery` |

Optional blocks: `{ ... }`, conditional `{? ... }`; use `DBSIMPLE_SKIP` to drop a block.
Query attributes: `-- CACHE: 10m, table.id`, `-- BLOB_OBJ: 1`.
Result transforms: `ARRAY_KEY*`, `PARENT_KEY`.

### `DbSimple\Connect` (lazy legacy wrapper)

- `__construct($dsn)` — stores DSN, does not connect.
- `static get($dsn): Connect` — static pool keyed by DSN; same DSN returns the same instance.
- `getShema()` / `getSchema()` — scheme name (typo kept for BC, correct alias added).
- `__call($method, $params)` — lazy `connect()` then forwards to `Database`.
- `selectPage(&$total, $query)` — special case for by-reference total.
- `connect($dsn)` — parse + instantiate adapter, mirror `error`/`errmsg`, apply prefixes/logger/cacher.
- `addInit($query, ...)` — queue a query executed on first connection.
- `setErrorHandler($handler)` — `callable|null|false`; `null` = default, `false` = disabled.
- `errorHandler($msg, $info)` — default handler: throws `DatabaseException`; under `@` does nothing (checks PHP 8 insuppressible-level mask).
- `setLogger`, `setCacher`, `setIdentPrefix`, `setCachePrefix` — mirrored to the database.

Public properties: `$error`, `$errmsg`.

### `DbSimple\LastError` (abstract)

- Public `$error: array|null`, `$errmsg: string|null`.
- `setErrorHandler($handler)`, `addIgnoreInTrace($name)`, `findLibraryCaller(): array`.

### Other classes

- `DbSimple\SubQuery` — `__construct(array $q)`, `get(&$ph): string`.
- `DbSimple\CacherImpl` — `__construct(callable $callback)`, `load($id)`, `save($data, $id, $tags = [], $lifetime = false)`.
- `DbSimple\Exception\DatabaseException extends \RuntimeException` — `__construct(string $message, array $errorInfo = [], ?Throwable $previous = null)`, `getErrorInfo(): array`.
- `DbSimple\Adapter\Mysqli` — public `$link: \mysqli|null`, `DEFAULT_SQL_MODE`; session `sql_mode` applied by default (`sql_mode=off` disables).
- `DbSimple\Adapter\Mypdo` — private PDO link, `DEFAULT_SQL_MODE`; PDO MySQL.
- `DbSimple\Adapter\Litepdo` — private PDO link; `createFunction($function_name, $callback, $num_args)`, `createAggregate($function_name, $step_func, $finalize_func, $num_args)`.
- `DbSimple\Adapter\MysqliBlob` / `MysqlBlob` — `read`, `write`, `close`, `length`, `getDatabase`; `MysqlBlob` is legacy/unused.
- `DbSimple\AdapterInterface` — empty marker; `DbSimple\BlobInterface` — `read`, `write`, `close`, `length`.

## DSN / wiring facts

Supported schemes in the working tree:

| Scheme | Adapter |
|---|---|
| `mysqli://`, `mysql://`, `mariadb://` | `DbSimple\Adapter\Mysqli` |
| `mypdo://` | `DbSimple\Adapter\Mypdo` |
| `litepdo://`, `sqlite://` | `DbSimple\Adapter\Litepdo` |

`mssql://` / `sqlsrv://` and `DbSimple\Adapter\Dblib` were removed in the working tree (MSSQL/PDO_DBLIB is no longer supported). HEAD `1.3.0` still contains Dblib.

Examples:

```php
Generic::connect('mysqli://user:pass@127.0.0.1/db?enc=utf8mb4');
Generic::connect('mysqli:unix_socket=/run/mysqld/mysqld.sock;user=root;pass=;dbname=db');
Generic::connect('mypdo:host=127.0.0.1;port=3306;dbname=db;charset=utf8mb4');
Generic::connect('litepdo:///var/lib/app/db.sqlite');
Generic::connect(['scheme' => 'litepdo', 'path' => '/tmp/db.sqlite']);
```

## Global constants

Defined guarded in `Database.php`, `Generic.php`, `Connect.php`:

- `DBSIMPLE_SKIP` = `log(0)` (`-INF` float) — skip an optional SQL block.
- `DBSIMPLE_ARRAY_KEY` = `'ARRAY_KEY'`
- `DBSIMPLE_PARENT_KEY` = `'PARENT_KEY'`

No global functions.

## Tests

Environment used for the last run: PHP **8.2.30**, PHPUnit **11.5.58**, PHPStan **2.4.0**, MariaDB **13.0.2** (local).

```bash
cd /var/www/imaginaria/Core.DBSimple
composer install
composer test        # SQLite + generic/Connect tests; MySQL tests skipped without env
composer phpstan     # level 5, 0 errors
```

MySQL integration is enabled by:

```bash
DBSIMPLE_MYSQL_HOST=127.0.0.1 \
DBSIMPLE_MYSQL_USER=... \
DBSIMPLE_MYSQL_PASS=... \
DBSIMPLE_MYSQL_DB=dbsimple_test \
composer test
```

Actual counts:

- Without MySQL env: **46 tests, 120 assertions, 13 skipped**.
- With MySQL env: **46 tests, 152 assertions**, all pass.
- PHPStan level 5: **0 errors**. Higher levels are not clean (many missing type declarations).

## Wiring into a project

Published package name: `imaginaria/dbsimple`.

```bash
composer require imaginaria/dbsimple
```

Local path repository (current repository has no `version` field and no git tags):

```json
{
  "repositories": [
    {"type": "path", "url": "../Core.DBSimple", "options": {"symlink": true}}
  ],
  "require": {
    "imaginaria/dbsimple": "dev-master"
  }
}
```

Use `"*@dev"` or `"dev-master"`; a version constraint like `^1.3` will not resolve unless you add `"version": "1.3.0"` to `composer.json` or create a git tag. A consumer that pins a release constraint needs either that version field/tag or a requirement change.

## Status / TODO / integrations

- Current uncommitted work: PHP 8.2 hardening — Dblib removed; connection errors preserved; `Connect` default handler throws `DatabaseException` instead of `echo`+`exit`; `@` suppression fixed for PHP 8; PHPUnit/PHPStan/CI added; Composer extensions moved to `suggest`; license aligned to source headers.
- `Generic::connect()` returns `null` for invalid DSN, throws `\InvalidArgumentException` for unknown scheme.
- `Connect` default error handler: throws `DatabaseException`; `@` suppresses it; `setErrorHandler(false)` disables it.
- BLOB support is real only in `Mysqli`; PDO adapters return `null` for `blob()`.
- `Mysqli`/`Mypdo` `selectPage()` still uses `SQL_CALC_FOUND_ROWS` + `FOUND_ROWS()`. Deprecated since MySQL 8.0.17; MariaDB works. Replacement with a `COUNT(*)` fallback is a separate task.
- `MysqlBlob` is legacy and unused; kept for BC.
- `AdapterInterface` is an empty marker.
- `composer.lock` is gitignored; for a library this is intentional.
- PHP 8.3/8.4 are covered by CI, not by a local runtime here (only 8.2.30 is installed).
- PHPStan baseline is level 5; level 6+ requires adding parameter/return types across the legacy API.
- No git tags exist; releases currently live in commit messages (`1.0.1`, `1.1`, `1.2`, `1.2.1`, `1.3.0`).

---

## History (changelog)

### 1.3.0 — 2026-12-05 (`0ca5257`)

- PHP 8.2 port snapshot committed.
- Namespaced `DbSimple\*` classes, DSN parsing, adapters, caching, placeholders.
- Added `CacherImpl`; SQL mode moved to session scope; `mysqli_fetch_fields()` PHP 8 handling.

### Unreleased — working tree, 2026-12-05

- Removed `DbSimple\Adapter\Dblib` and `mssql`/`sqlsrv` aliases; removed `ext-pdo_dblib` from `suggest`.
- `Connect`: fixed `@` suppression for PHP 8, removed `exit()`, default handler now throws `DbSimple\Exception\DatabaseException`; added `DatabaseException::getErrorInfo()`.
- Connection errors preserved via `Database::_failConnection()` / `_noConnection()`; adapters no longer mask them with null-method errors.
- `Generic::connect()` unknown scheme now throws `\InvalidArgumentException` instead of `E_USER_ERROR`.
- Composer: only `php >=8.2` required; extensions in `suggest`; added PHPUnit/PHPStan dev deps and scripts.
- Added `tests/` (46 tests), `phpunit.xml`, `phpstan.neon`, `.github/workflows/ci.yml`.
- PHPStan level 5 brought to 0 errors; fixed `escape(null, true)` deprecation, `serialize(Closure)` edge cases, constructor return values, dead `isset` checks.
- License aligned to `LGPL-2.1-or-later`; added `LICENSE`.

### 1.2.1 / 1.2 / 1.1 / 1.0.1 — 2022-05-31

- Initial namespace-port releases and fixes; see git commits `b0c9bf3`, `96887c3`, `c3f095f`, `7a67ad8`.
