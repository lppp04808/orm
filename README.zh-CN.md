# pixiaoka/orm

[![CI](https://github.com/lppp04808/orm/actions/workflows/ci.yml/badge.svg)](https://github.com/lppp04808/orm/actions/workflows/ci.yml)
[![Packagist Version](https://img.shields.io/packagist/v/pixiaoka/orm.svg)](https://packagist.org/packages/pixiaoka/orm)
[![PHP Version](https://img.shields.io/packagist/php-v/pixiaoka/orm.svg)](https://packagist.org/packages/pixiaoka/orm)
[![License](https://img.shields.io/packagist/l/pixiaoka/orm.svg)](./LICENSE)

[English](./README.md) | **简体中文**

## 项目概览

面向 PHP 8.3+ 的注解驱动 Active Record ORM，基于 PDO，零第三方运行时包依赖。

- **严格持久化类型：** 原生 PHP 属性、JSON、回退枚举、Decimal 与自定义 `Castable` 值对象。
- **灵活身份规则：** 生成主键与有序复合自然主键，并校验身份完整性。
- **高效安全写入：** 语义脏跟踪、乐观锁、软删除、UPSERT 和批量插入。
- **显式启用自动时间戳：** 只有标注 `#[CreatedAt]` 或 `#[UpdatedAt]` 的字段才会自动维护；未标注的 `created_at` 和 `updated_at` 是普通列。
- **可靠事务：** 嵌套 SAVEPOINT，回滚恢复字段与实体原始快照。
- **可预测查询：** 实体查询重新读取数据库，支持只读关系、显式预加载、关联过滤、复杂 SQL 和原始数组结果。
- **适配常驻运行时：** Fiber/协程感知的命名会话、O(1) LRU 语句缓存、元数据缓存及可观测性。

核心库不依赖框架、不隐式创建 PDO，也不强制使用连接池。
内置结构读取、模型生成与 Schema 差异预览，覆盖日常开发工作流。
完整手册详细说明运行边界、并发规则和各数据库方言的差异。

## 环境要求

- PHP **8.3 或更高版本**。
- `ext-pdo` 以及所用数据库对应的 PDO 驱动。
- SQLite、MySQL 或 PostgreSQL，用于相应方言功能。
- 运行默认本地测试套件需要 `ext-pdo_sqlite`。
- 使用 Composer 安装包和开发工具。

在应用中安装：

```bash
composer require pixiaoka/orm
```

本包没有第三方运行时 Composer 依赖。
它提供 `Pixiaoka\Orm\` 命名空间和 `pixiaoka-orm` 模型生成命令。

## 30 秒快速开始

下面使用内存 SQLite 演示；实际应用请自行创建并维护表结构。
安装包后，把示例保存为 Composer 项目根目录下的 `quick-start.php`，执行 `php quick-start.php`。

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
    $user->save();                              // 创建

    $found = User::find(['id' => $user->id]);  // 按主键读取
    $found->name = 'Alice Updated';
    $found->save();                            // 只更新脏字段

    $active = User::query()->where('active', true)->get(); // 条件查询
    User::transaction(function () use ($found): void {
        $found->delete();                      // 在事务中删除
    });
});
```

`Session::scope()` 在正常返回或异常时都会恢复此前的会话。
每个 Fiber 或协程都需要在内部绑定独立的 PDO/Gateway。`Session::get()` 只查找当前上下文的会话。

## 文档导航

按需选择主题；以下链接均打开中文完整手册中的具体章节。

| 主题 | 手册章节 |
|---|---|
| 安装初始化、会话、Fiber 与连接池 | [初始化](./USAGE.zh-CN.md#1-初始化) |
| PDOStatement 缓存配置与生命周期 | [语句缓存](./USAGE.zh-CN.md#语句缓存) |
| 模型、类型转换、时间、版本与软删除 | [定义模型](./USAGE.zh-CN.md#2-定义模型) |
| 关系、预加载、关联过滤与计数 | [只读关系与预加载](./USAGE.zh-CN.md#3-只读关系与预加载) |
| 创建、读取、更新、删除与刷新 | [Active Record](./USAGE.zh-CN.md#4-active-record) |
| 条件、排序、分页与查询克隆 | [查询构建器](./USAGE.zh-CN.md#5-查询构建器) |
| JOIN、聚合、子查询、UNION 与原生 SQL | [复杂查询](./USAGE.zh-CN.md#6-复杂查询) |
| 非递归 SELECT CTE（`withCte()` 与 `fromCte()`） | [公用表表达式](./USAGE.zh-CN.md#66-公用表表达式cte) |
| 条件写、UPSERT 与行锁 | [条件写入](./USAGE.zh-CN.md#7-条件-update--deleteupsert-与行锁) |
| 批量插入与仅有生成主键的模型 | [批量插入](./USAGE.zh-CN.md#8-批量插入) |
| 嵌套事务与回滚保证 | [事务](./USAGE.zh-CN.md#9-事务) |
| 已持久化实体身份与复合主键 | [主键规则](./USAGE.zh-CN.md#13-主键规则) |
| 数据库结构读取与模型生成 | [独立模型生成器](./USAGE.zh-CN.md#14-独立模型生成器) |
| 索引声明与绝不自动执行的 Schema 差异 | [Schema 差异对比](./USAGE.zh-CN.md#16-索引声明与-schema-差异对比) |
| SQL、事务与会话事件 | [可观测性](./USAGE.zh-CN.md#17-可观测性) |
| 本地与真实数据库验收 | [测试与验收](./USAGE.zh-CN.md#18-测试与真实数据库验收) |

英文阅读请访问 [英文首页](./README.md) 或 [英文完整手册](./USAGE.md)。

## PDO、ORM 与语句缓存基准

2026-11-29 在本机 Docker 中以源码提交 `890647f` 顺序测量，使用 PHP 8.3.13（Linux x86_64）、CLI OPcache 和 PDO 原生预处理。SQLite 3.45.3 使用内存库，MySQL 8.4.13 和 PostgreSQL 16.16 分别运行在独立的本地容器中。两套脚本均按场景预热 1 轮、计时 5 轮。以下均为每个场景一次完整运行的耗时中位数，单位为毫秒。

### ORM 微基准

`bench/benchmark.php` 使用 1,000 位作者的数据，每位作者对应一篇文章。每轮 ORM 测量创建新的 Gateway，使用默认容量为 64 的预处理语句缓存。

| 场景 | SQLite | MySQL | PostgreSQL |
|---|---:|---:|---:|
| PDO `fetchAll()`（1,000 行） | 0.553 | 0.904 | 1.066 |
| `Builder::rows()`（1,000 行） | 0.605 | 0.932 | 0.908 |
| `Builder::get()`（1,000 个实体） | 7.710 | 7.984 | 7.726 |
| PDO 查询 500 个不同主键 | 0.532 | 29.407 | 33.103 |
| `Entity::find()` 查询 500 个不同主键 | 8.233 | 47.084 | 50.316 |
| PDO 重复查询同一主键 500 次 | 0.501 | 29.304 | 33.309 |
| `Entity::find()` 重复查询同一主键 500 次 | 8.254 | 46.621 | 50.385 |
| 预加载 500 位作者的文章 | 35.892 | 36.471 | 34.837 |
| 预加载 1,000 位作者的文章 | 86.918 | 121.148 | 75.290 |
| `insertAll()` 批量插入 500 行 | 38.899 | 13.926 | 20.114 |
| `save()` 逐条插入 500 行 | 40.171 | 65.667 | 65.708 |
| `increment()` 更新 200 行 | 1.952 | 20.787 | 19.840 |

PDO 主键查询在每轮预处理一次，返回数组。两种 `Entity::find()` 场景每轮均执行 500 条 `SELECT`，并水合 500 个独立实体。三种数据库在两种预加载规模下均执行 2 条 SQL。写入耗时不含测试数据准备及外层事务的开启和回滚。

### 预处理语句缓存

`bench/statement_cache.php` 使用独立的 500 行测试数据。原生 PDO 路径每次执行前都调用 `prepare()`。缓存 0 和缓存 64 每轮创建一个相应容量的 `PdoConnection`，执行同样的 SQL。

| 数据库 | 场景 | 原生 PDO | 缓存 0 | 缓存 64 |
|---|---|---:|---:|---:|
| SQLite | 按主键读取数组 500 次 | 1.910 | 1.947 | 0.698 |
| SQLite | 更新 200 行 | 0.561 | 0.614 | 0.308 |
| SQLite | 读取 500 行数组 | 0.130 | 0.132 | 0.125 |
| MySQL | 按主键读取数组 500 次 | 59.489 | 59.695 | 30.070 |
| MySQL | 更新 200 行 | 31.057 | 32.960 | 18.321 |
| MySQL | 读取 500 行数组 | 0.350 | 0.373 | 0.324 |
| PostgreSQL | 按主键读取数组 500 次 | 91.754 | 101.753 | 34.034 |
| PostgreSQL | 更新 200 行 | 40.581 | 56.998 | 19.668 |
| PostgreSQL | 读取 500 行数组 | 0.556 | 0.518 | 0.387 |

同一脚本还在这组 500 行数据上测量了语句缓存容量为 64 时的完整 ORM 路径。

| 场景 | SQLite | MySQL | PostgreSQL |
|---|---:|---:|---:|
| `Entity::find()` 查询 500 个不同主键 | 5.844 | 42.069 | 51.362 |
| `increment()` 更新 200 行 | 1.885 | 21.117 | 20.741 |
| `Builder::rows()`（500 行） | 0.160 | 0.419 | 0.642 |
| `Builder::get()`（500 个实体） | 2.058 | 2.291 | 2.380 |

在仓库根目录运行两套脚本：

```bash
driver=sqlite
php -d opcache.enable_cli=1 bench/benchmark.php --driver="$driver" --rows=1000 --rounds=5 --warmup=1
php -d opcache.enable_cli=1 bench/statement_cache.php "$driver"
```

测量 MySQL 或 PostgreSQL 时，将 `driver` 改为 `mysql` 或 `pgsql`，并导出 `BENCH_DSN`、`BENCH_USER` 和 `BENCH_PASSWORD`。测试库需允许脚本创建和删除基准表。配置及驱动行为见[语句缓存手册](./USAGE.zh-CN.md#语句缓存)。

## 本地测试

先安装开发依赖，再执行检查：

```bash
composer install
composer test
composer analyse
```

`composer test` 运行 PHPUnit；`composer analyse` 对生产代码运行 PHPStan。
MySQL/PostgreSQL 配置见 [真实数据库验收](./USAGE.zh-CN.md#18-测试与真实数据库验收)。

## License

基于 [MIT License](./LICENSE) 发布。
