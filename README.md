# pixiaoka/orm

[![CI](https://github.com/lppp04808/orm/actions/workflows/ci.yml/badge.svg)](https://github.com/lppp04808/orm/actions/workflows/ci.yml)
[![Packagist Version](https://img.shields.io/packagist/v/pixiaoka/orm.svg)](https://packagist.org/packages/pixiaoka/orm)
[![PHP Version](https://img.shields.io/packagist/php-v/pixiaoka/orm.svg)](https://packagist.org/packages/pixiaoka/orm)
[![License](https://img.shields.io/packagist/l/pixiaoka/orm.svg)](./LICENSE)

**English** | [简体中文](./README.zh-CN.md)

## Overview

An attribute-driven Active Record ORM for PHP 8.3+, built on PDO with zero runtime package dependencies.

- **Strict persistence types:** native PHP properties, JSON, backed enums, Decimal, and custom `Castable` values.
- **Flexible identities:** generated keys and ordered composite natural keys with complete-key validation.
- **Efficient writes:** semantic dirty tracking, optimistic locking, soft deletion, UPSERT, and batch inserts.
- **Explicit automatic timestamps:** only fields marked with `#[CreatedAt]` or `#[UpdatedAt]` are maintained automatically. Unmarked `created_at` and `updated_at` fields are ordinary columns.
- **Safe transactions:** nested SAVEPOINTs and rollback restoration for fields and entity snapshots.
- **Predictable queries:** fresh entity reads, read-only relations, eager loading, relation filters, advanced SQL, and raw results.
- **Runtime ready:** Fiber/coroutine-aware named sessions, an O(1) LRU statement cache, metadata cache, and observability.

The library does not require a framework, create PDO connections implicitly, or impose a connection pool.
Schema inspection, model generation, and schema-diff previews are included for development workflows.
Read the full guide for operational boundaries, concurrency rules, and database-specific behavior.

## Requirements

- PHP **8.3 or newer**.
- `ext-pdo` and the PDO driver for your database.
- SQLite, MySQL, or PostgreSQL for the corresponding dialect features.
- `ext-pdo_sqlite` to run the default local test suite.
- Composer to install the package and development tools.

Install the library in your application:

```bash
composer require pixiaoka/orm
```

The package has no third-party runtime Composer dependencies.
It exposes the `Pixiaoka\Orm\` namespace and the `pixiaoka-orm` model-generator command.

## 30-second Quick Start

The following example uses an in-memory SQLite database; create your own schema in real applications.
After installing the package, save this example as `quick-start.php` in your Composer project root and run `php quick-start.php`.

```php
<?php

use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\PrimaryKey;
use Pixiaoka\Orm\Entity;
use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Gateway\PdoConnection;
use Pixiaoka\Orm\Session;

require __DIR__ . '/vendor/autoload.php';

final class User extends Entity
{
    #[Column, PrimaryKey(generated: true)]
    public int $id;
    #[Column]
    public string $name;
    #[Column]
    public bool $active = true;
    public static function table(): string { return 'user'; }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE user (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, active INTEGER)');
Session::scope(new EntityGateway(new PdoConnection($pdo)), function (): void {
    $user = new User();
    $user->name = 'Alice';
    $user->save();                              // Create

    $found = User::find(['id' => $user->id]);  // Read
    $found->name = 'Alice Updated';
    $found->save();                            // Update dirty fields

    $active = User::query()->where('active', true)->get(); // Query
    User::transaction(function () use ($found): void {
        $found->delete();                      // Delete atomically
    });
});
```

`Session::scope()` restores the previous session on return or exception.
Bind an independent PDO/Gateway inside each Fiber or coroutine. `Session::get()` only looks in the current context.

## Documentation

Start with the topics you need; every link opens a section of the complete English guide.

| Topic | Guide |
|---|---|
| Installation, sessions, fibers, and connection pools | [Initialization](./USAGE.md#1-initialization) |
| PDOStatement cache configuration and lifecycle | [Statement cache](./USAGE.md#statement-cache) |
| Models, casts, timestamps, versions, and soft deletion | [Defining models](./USAGE.md#2-defining-models) |
| Relations, eager loading, filters, and counts | [Read-only relations](./USAGE.md#3-read-only-relations-and-eager-loading) |
| Create, read, update, delete, and refresh | [Active Record](./USAGE.md#4-active-record) |
| Conditions, ordering, pagination, and query cloning | [Query Builder](./USAGE.md#5-query-builder) |
| Joins, aggregates, subqueries, UNION, and raw SQL | [Advanced queries](./USAGE.md#6-advanced-queries) |
| Non-recursive SELECT CTEs with `withCte()` and `fromCte()` | [Common table expressions](./USAGE.md#66-common-table-expressions-ctes) |
| Conditional writes, UPSERT, and row locks | [Conditional writes](./USAGE.md#7-conditional-update--delete-upsert-and-row-locks) |
| Batch inserts and models with only a generated key | [Batch insert](./USAGE.md#8-batch-insert) |
| Nested transactions and rollback guarantees | [Transactions](./USAGE.md#9-transactions) |
| Persisted identity and composite keys | [Primary-key rules](./USAGE.md#13-primary-key-rules) |
| Database inspection and model generation | [Model generator](./USAGE.md#14-standalone-model-generator) |
| Index declarations and non-executing schema diffs | [Schema diffs](./USAGE.md#16-index-declarations-and-schema-diffs) |
| SQL, transaction, and session events | [Observability](./USAGE.md#17-observability) |
| Local and real-database verification | [Testing](./USAGE.md#18-testing-and-real-database-verification) |

For Chinese, read the [Chinese home page](./README.zh-CN.md) or [complete Chinese guide](./USAGE.zh-CN.md).

## PDO, ORM, and statement-cache benchmark

Measured sequentially in local Docker on 2026-11-29 using source revision `890647f`, PHP 8.3.13 (Linux x86_64), CLI OPcache, and native prepares. SQLite 3.45.3 ran in memory. MySQL 8.4.13 and PostgreSQL 16.16 ran in separate local containers. Both scripts used one warmup and five timed rounds per scenario. All values below are local medians in milliseconds per scenario.

### ORM microbenchmark

`bench/benchmark.php` uses a fixture of 1,000 authors and one article per author. Each ORM round uses a new Gateway with the default 64-entry prepared-statement cache.

| Scenario | SQLite | MySQL | PostgreSQL |
|---|---:|---:|---:|
| PDO `fetchAll()` (1,000 rows) | 0.553 | 0.904 | 1.066 |
| `Builder::rows()` (1,000 rows) | 0.605 | 0.932 | 0.908 |
| `Builder::get()` (1,000 entities) | 7.710 | 7.984 | 7.726 |
| PDO lookup, 500 distinct primary keys | 0.532 | 29.407 | 33.103 |
| `Entity::find()`, 500 distinct primary keys | 8.233 | 47.084 | 50.316 |
| PDO lookup, same primary key 500 times | 0.501 | 29.304 | 33.309 |
| `Entity::find()`, same primary key 500 times | 8.254 | 46.621 | 50.385 |
| Eager load articles for 500 authors | 35.892 | 36.471 | 34.837 |
| Eager load articles for 1,000 authors | 86.918 | 121.148 | 75.290 |
| `insertAll()` (500 rows) | 38.899 | 13.926 | 20.114 |
| `save()` loop (500 inserts) | 40.171 | 65.667 | 65.708 |
| `increment()` (200 updates) | 1.952 | 20.787 | 19.840 |

The PDO primary-key reference prepares once per round and fetches arrays. Both `Entity::find()` scenarios execute 500 `SELECT` statements per round and hydrate 500 independent entities. Eager loading executes two SQL statements at both fixture sizes on all three backends. The write timings exclude fixture setup and the outer transaction's start and rollback.

### Prepared-statement cache

`bench/statement_cache.php` uses a separate 500-row fixture. Native PDO prepares on each execution. Cache 0 and Cache 64 run the same SQL through a new `PdoConnection` per round with the indicated capacity.

| Backend | Scenario | Native PDO | Cache 0 | Cache 64 |
|---|---|---:|---:|---:|
| SQLite | 500 primary-key array lookups | 1.910 | 1.947 | 0.698 |
| SQLite | 200 updates | 0.561 | 0.614 | 0.308 |
| SQLite | Read 500 rows as arrays | 0.130 | 0.132 | 0.125 |
| MySQL | 500 primary-key array lookups | 59.489 | 59.695 | 30.070 |
| MySQL | 200 updates | 31.057 | 32.960 | 18.321 |
| MySQL | Read 500 rows as arrays | 0.350 | 0.373 | 0.324 |
| PostgreSQL | 500 primary-key array lookups | 91.754 | 101.753 | 34.034 |
| PostgreSQL | 200 updates | 40.581 | 56.998 | 19.668 |
| PostgreSQL | Read 500 rows as arrays | 0.556 | 0.518 | 0.387 |

The same script also measures full ORM paths with Cache 64 on that smaller fixture.

| Scenario | SQLite | MySQL | PostgreSQL |
|---|---:|---:|---:|
| `Entity::find()` (500 distinct primary keys) | 5.844 | 42.069 | 51.362 |
| `increment()` (200 updates) | 1.885 | 21.117 | 20.741 |
| `Builder::rows()` (500 rows) | 0.160 | 0.419 | 0.642 |
| `Builder::get()` (500 entities) | 2.058 | 2.291 | 2.380 |

Run both scripts from the repository root:

```bash
driver=sqlite
php -d opcache.enable_cli=1 bench/benchmark.php --driver="$driver" --rows=1000 --rounds=5 --warmup=1
php -d opcache.enable_cli=1 bench/statement_cache.php "$driver"
```

For `mysql` or `pgsql`, set `driver` accordingly and export `BENCH_DSN`, `BENCH_USER`, and `BENCH_PASSWORD` for a test database where the scripts can create and drop their benchmark tables. See the [statement-cache guide](./USAGE.md#statement-cache) for configuration and driver behavior.

## Local Tests

Install development dependencies before running the checks:

```bash
composer install
composer test
composer analyse
```

`composer test` runs PHPUnit; `composer analyse` runs PHPStan against production code.
See the [real-database verification guide](./USAGE.md#18-testing-and-real-database-verification) for MySQL/PostgreSQL.

## License

Released under the [MIT License](./LICENSE).
