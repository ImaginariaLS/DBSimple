# DBSimple

DbSimple: Simplest but powerful interface to work with various relational databases.
(C) Dmitry Koterov. Namespace port: Karel Wintersky.

## Requirements

- PHP 8.2+
- `ext-pdo` + `ext-mysqli`
- One of: `ext-pdo_mysql` (Mypdo), `ext-pdo_sqlite` (Litepdo), `ext-pdo_dblib` (Dblib)

## Adapters

| DSN scheme | Adapter |
|---|---|
| `mysqli://`, `mysql://`, `mariadb://` | `DbSimple\Adapter\Mysqli` |
| `mypdo://` | `DbSimple\Adapter\Mypdo` |
| `litepdo://`, `sqlite://` | `DbSimple\Adapter\Litepdo` |
| `dblib://`, `mssql://` | `DbSimple\Adapter\Dblib` |

## DSN examples

```php
use DbSimple\Generic;

// URL style
$db = Generic::connect('mysqli://user:pass@127.0.0.1/database?enc=utf8mb4');

// PDO-style for MySQL
$db = Generic::connect('mysqli:unix_socket=/run/mysqld/mysqld.sock;user=root;pass=;dbname=database');
$db = Generic::connect('mypdo:host=127.0.0.1;port=3306;dbname=database;charset=utf8mb4');

// File databases
$db = Generic::connect('litepdo:///var/lib/app/database.sqlite');
$db = Generic::connect('litepdo:/var/lib/app/database.sqlite');
```

MySQL adapters apply a strict `sql_mode` to the session by default. Override it with the
`sql_mode` DSN parameter or disable it with `sql_mode=off`:

```
mysqli://user:pass@host/db?sql_mode=ANSI_QUOTES
mysqli://user:pass@host/db?sql_mode=off
```

## Usage

```php
$db->query('INSERT INTO t (name) VALUES (?)', 'value');
$rows = $db->select('SELECT * FROM t WHERE id IN (?a)', [[1, 2, 3]]);
$row  = $db->selectRow('SELECT * FROM t WHERE id = ?d', $id);
$col  = $db->selectCol('SELECT name FROM t');
$cell = $db->selectCell('SELECT COUNT(*) FROM t');

$total = 0;
$page  = $db->selectPage($total, 'SELECT * FROM t ORDER BY id LIMIT ?d, ?d', 0, 20);
```

Query attributes (`-- CACHE: 10m, table.id`, `-- BLOB_OBJ: 1`) and the
`DBSIMPLE_SKIP` placeholder work as before.
