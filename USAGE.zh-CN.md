# ORM 内核使用指南

English: [USAGE.md](./USAGE.md) | 首页：[README.zh-CN.md](./README.zh-CN.md)

命名空间 `Pixiaoka\Orm\`，独立 Composer 包代码在 `src/`。这是一个独立于 webman 的 Active Record ORM 内核，通过注解定义字段和主键，在网关层做类型进出转换。

## 1. 初始化

ORM 不依赖 webman，也不拥有 PDO 或强制连接池。普通 PHP-FPM 可在请求开始时登记 Session，并在 `finally` 中调用 `Session::discard()`。并发执行时，在各自的上下文中绑定 Session。可以用作用域在操作退出时自动清理绑定。

```php
use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Gateway\PdoConnection;
use Pixiaoka\Orm\Session;

$pdo = new \PDO('mysql:host=...;dbname=...', 'user', 'pass');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

Session::use(new EntityGateway(new PdoConnection($pdo)));
try {
    // 业务操作
} finally {
    Session::discard();
}

// 在每个 Fiber/协程内部创建或借用独立连接。
$fiber = new \Fiber(static function (): void {
    $pdo = new \PDO('mysql:host=...;dbname=...', 'user', 'pass');
    Session::scope(new EntityGateway(new PdoConnection($pdo)), static function (): void {
        // 此 Fiber 中的业务操作。
    });
});
$fiber->start();

// 也可省略回调，手动管理作用域；必须在同一个 Context 中关闭。
$scope = Session::scope(new EntityGateway(new PdoConnection($pdo)));
try {
    // 业务操作
} finally {
    $scope->close();
}
```

作用域不关闭 PDO，应用负责创建、重连、健康检查及归还。`Session::discard()` 会回滚当前上下文遗留的整条受管事务链并解除绑定；`Session::scope()` 关闭时先执行同样的清理，再恢复此前的 Session，即使回滚失败也会恢复绑定并透传异常。事务回调内清理 Session 后不能继续提交。

同一个 `EntityGateway` 从绑定成功到 `discard()` / 作用域释放为止，整个活跃读写生命周期都只能属于一个 Context，不限于事务期间。另一个 Fiber/协程尝试绑定会提前抛出 `LogicException`，避免覆盖 `lastInsertId()` 或交错异步驱动协议包。同一 Context 的重复绑定采用引用计数，嵌套作用域会恢复外层归属。

### 语句缓存

`PdoConnection` 使用原始 SQL 文本作为键，在 O(1) LRU 缓存中保留最多 64 个可复用的 `PDOStatement` 对象。命中时跳过 `PDO::prepare()` 和 PostgreSQL dollar-quote 规范化；每次执行仍会按当前值的实际标量类型重新绑定参数。

```php
$pdo = new \PDO($dsn, $user, $password, [
    \PDO::ATTR_EMULATE_PREPARES => false,
]);

$connection = new PdoConnection($pdo);                         // 默认容量：64
$bounded = new PdoConnection($pdo, statementCacheSize: 128);   // 自定义 LRU 容量
$uncached = new PdoConnection($pdo, statementCacheSize: 0);    // 禁用语句缓存

$connection->clearStatementCache(); // 显式释放缓存的语句句柄
```

容量为负数时抛出 `InvalidArgumentException`。长度超过 4096 字节的 SQL 和 SAVEPOINT 控制语句不进入缓存，避免一次性批量语句挤掉可复用查询。查询和写入路径都会在 `finally` 中关闭游标，包括只读取部分结果的情况；绑定或执行失败会剔除对应语句，`forceRollback()` 也会清空缓存。DDL 可能使服务端执行计划失效，因此应保留原始异常，并仅在业务语义允许时重试操作。

缓存属于单个 `PdoConnection`，不是 PDO 全局缓存，也不会在独立 Gateway 之间共享。它减少各支持驱动的客户端 prepare 开销，并在 pdo_pgsql 上保留服务端预备语句。实测 pdo_mysql 的 mysqlnd 驱动在关闭游标后，即使复用同一个语句对象再次执行，仍可能重新发起服务端 PREPARE；语句复用不保证消除 MySQL 服务端 PREPARE 往返。应针对目标驱动和工作负载实测，不能把缓存当作通用的性能保证。

### 命名会话与多数据源

```php
Session::use($writerGateway);                 // 默认名 default
Session::use($readerGateway, 'readonly');
try {
    $reader = Session::get('readonly')->gateway;
    // 模型静态 API 默认选择 default；显式 Builder 可选择其他数据源。
    $rows = (new \Pixiaoka\Orm\Query\Builder(User::class, $reader))
        ->where('active', true)
        ->get();

    // default 临时切到 reader，正常返回或异常都恢复 writer。
    $count = Session::scope($readerGateway, fn (): int => User::query()->count());

    Session::discard('readonly');             // 只清理 readonly
} finally {
    Session::discard(null);                    // 清理当前 Context 的全部命名会话
}
```

`use()`、`get()` 与 `scope()` 的 `$name` 默认都是 `'default'`。`discard()` 省略参数或传入 `null` 时，清理当前上下文的全部绑定。传入名称时，只清理该名称的绑定。命名会话分别维护事务与回滚状态，跨数据源的实体不能隐式换绑。多个会话需要各自独立的 PDO/Gateway，不能借此共享一个并发物理连接。

### ManagedConnection 与连接池

`PdoConnection` 实现可选的 `ManagedConnection`，除基础 SQL 契约外还提供：

- `ping(): bool`：执行轻量存活探测，断线或失败返回 `false`，不向连接池泄漏驱动异常；
- `forceRollback(): bool`：回滚整条物理事务链，成功后把嵌套深度重置为零；
- 嵌套事务：最外层用原生 PDO 事务，后续层级用 SAVEPOINT。

连接池可在借出或归还时调用 `ping()`，但归还前必须先通过 `Session::discard()` 正常清理 ORM 上下文。`ping()` 不证明未提交事务的结果，`forceRollback()` 也不能被用来掩盖 commit/rollback 结果未知；结果未知时仍应废弃连接、Gateway 和关联实体。只实现旧 `Connection` 的装饰器无需添加这两个方法，但它没有物理 SAVEPOINT 能力，嵌套事务行为见[事务](#9-事务)。

`Session::get($name)` 只在当前执行上下文查找 `$name`。缺少绑定时抛出 `LogicException`，即使根上下文已绑定同名会话也一样。Session 与事务均通过 `WeakMap` 按上下文对象身份隔离。`Session::scope()` 在正常返回或异常时恢复同一上下文中先前的绑定。如果省略回调，必须在创建作用域的上下文中调用 `close()`。

**从旧版本升级。** 删除 `Session::strict()` 和 `Session::isStrict()` 的调用。原来依赖根会话的 Fiber 或协程，需要先用 `Session::use()` 或 `Session::scope()` 绑定自己的 Gateway，再调用模型静态 API。

**webman 只是可选适配方式**，可在应用中间件中为每个请求调用上述作用域；不要把根 PDO 隐式共享给所有 Fiber。嵌套上下文必须显式选择连接，不隐式继承父上下文事务。PHP-FPM 每请求单连接无需池化；常驻进程和并发 Fiber/协程由应用或可选适配器负责连接租借与归还。SQLite 不允许多个未提交写事务并行；独立 PDO 的 Fiber 测试验证生命周期，不代表 SQLite 支持多个同时写事务。Swoole/Swow 仍应在真实扩展环境验证，不能仅以 Fiber 测试替代。

## 2. 定义模型

### 代理键（自增 ID）

```php
use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\CreatedAt;
use Pixiaoka\Orm\Annotation\PrimaryKey;
use Pixiaoka\Orm\Annotation\UpdatedAt;
use Pixiaoka\Orm\Entity;

final class User extends Entity
{
    #[Column]
    #[PrimaryKey(generated: true)]
    public int $id;

    #[Column]
    public string $name;

    #[Column]
    public int $age;

    #[Column]
    #[CreatedAt]
    public int $created_at;

    #[Column]
    #[UpdatedAt]
    public int $updated_at = 0;

    public static function table(): string
    {
        return 'user';
    }
}
```

### 复合自然主键

```php
final class OrderItem extends Entity
{
    #[Column]
    #[PrimaryKey(order: 1)]
    public int $order_id;

    #[Column]
    #[PrimaryKey(order: 2)]
    public string $sku;

    #[Column]
    public int $quantity;

    #[Column]
    #[CreatedAt]
    public int $created_at;

    #[Column]
    #[UpdatedAt]
    public int $updated_at = 0;

    public static function table(): string
    {
        return 'order_item';
    }
}
```

### 禁止：生成键和自然键混用

```php
// ❌ 一个模型里不能同时有 generated: true 和 order: N 的主键
```

### 字段类型支持

| PHP 类型 | 数据库 | 示例属性 |
|----------|--------|----------|
| `int` | INTEGER | `public int $count;` |
| `float` | REAL / FLOAT | `public float $amount;` |
| `string` | VARCHAR / TEXT | `public string $name;` |
| `bool` | 0/1 | `public bool $active;` |
| `array` | JSON | `public array $tags;` |
| `Pixiaoka\Orm\Cast\BcDecimal` | TEXT（高精度十进制） | `public BcDecimal $price;` |
| `BackedEnum` | 枚举的 int/string 值 | `public SampleStatus $status;` |
| `Castable` 实现 | 自定义标量表示 | `public Money $price;` |
| `DateTimeImmutable` | `Y-m-d H:i:s` UTC | `#[Temporal] public DateTimeImmutable $at;` |
| 可空 `?` 形式 | NULL | `public ?string $desc;` |

数组按 JSON 编解码，非法 JSON 或未知枚举值会抛 `CastException`。`BackedEnum` 只支持 int/string backed enum，不接受纯 enum。自定义值对象实现 `Castable`：

```php
use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Cast\Castable;

final readonly class Money implements Castable
{
    public function __construct(public int $cents) {}

    public function toDatabase(): int
    {
        return $this->cents;
    }

    public static function fromDatabase(int|float|string $value): static
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new \InvalidArgumentException('金额格式错误');
        }
        return new self((int) $value);
    }
}

// 以下属性位于 Entity 模型类内部：
#[Column]
public Money $price; // 数据库保存整数分，PHP 保存 Money
```

`toDatabase()` 可返回 int/float/string/null；非空字段仍按字段可空性约束。`fromDatabase()` 接收数据库标量，读写失败由 Caster 统一包装为 `CastException`。实现类应不可变或自行保证一致性，不要依赖对象中的瞬态属性表达持久化值。

### Decimal

PHP 8.3 可直接使用内置的 `Pixiaoka\Orm\Cast\BcDecimal`（纯字符串、不丢精度）。PHP 8.4 及以上也可以将 `BcMath\Number` 包装为 `Pixiaoka\Orm\Cast\Decimal` 接口实现：

```php
final class BcNumber implements Pixiaoka\Orm\Cast\Decimal
{
    public function __construct(private readonly BcMath\Number $n) {}

    public static function fromString(string|int $value): static
    {
        return new static(new BcMath\Number($value));
    }

    public function __toString(): string
    {
        return (string) $this->n;
    }
}
```

Decimal 与 `Castable` 一样在网关边界转换；字段按规范化数据库表示比较，等值新实例不会触发无意义 UPDATE。

### 值对象的语义脏跟踪

实体更新与关系刷新对对象字段按规范化数据库表示进行语义比较：等值的新 `Money`、`DateTimeImmutable`、Decimal 对象不会被误判为脏字段，也不会因此产生多余 UPDATE 或递增 `#[Version]`。不同时区但同一时刻的时间按其实际存储格式比较。绑定给 Builder 的 Castable 也经同一 Caster 规范化。

### DateTimeImmutable 的存储与展示格式

存储格式与展示格式彼此独立。以下属性都位于 Entity 模型类内部：

```php
use Pixiaoka\Orm\Annotation\Temporal;

// 默认：存成 UTC 秒级文本 "2026-11-13 21:17:45"
#[Column]
#[Temporal]
public DateTimeImmutable $happened_at;

// UTC 日期文本 / 原生 DATE；读取时是该日 UTC 零点
#[Column]
#[Temporal(Temporal::DATE)]
public DateTimeImmutable $happened_on;

// UTC 微秒文本；写入固定六位小数，读取兼容 PostgreSQL 返回的 0～6 位小数
#[Column]
#[Temporal(Temporal::TEXT_US)]
public DateTimeImmutable $precise_at;

// Unix 整数秒 / Unix 整数毫秒，均不经过浮点数转换
#[Column]
#[Temporal(Temporal::UNIX)]
public DateTimeImmutable $created_at;

#[Column]
#[Temporal(Temporal::UNIX_MS)]
public DateTimeImmutable $created_ms;

// 只影响 toArray()：UTC 存储与属性值不变，输出指定时区的展示字符串
#[Column]
#[Temporal(Temporal::TEXT_US, displayFormat: 'Y-m-d H:i:s.u P', displayTimezone: 'Asia/Shanghai')]
public DateTimeImmutable $published_at;
```

| 存储常量 | 写库值 | 读取结果 |
|---|---|---|
| `Temporal::TEXT` | `Y-m-d H:i:s` UTC | UTC 的 `DateTimeImmutable` |
| `Temporal::DATE` | `Y-m-d` UTC | 该日 UTC 零点 |
| `Temporal::TEXT_US` | `Y-m-d H:i:s.u` UTC | 保留微秒的 UTC 时间 |
| `Temporal::UNIX` | Unix 整数秒 | UTC 的 `DateTimeImmutable` |
| `Temporal::UNIX_MS` | Unix 整数毫秒 | 保留毫秒的 UTC 时间 |

`TEXT_US` 的数据库字段应保留六位小数，MySQL 用 `DATETIME(6)`，PostgreSQL 用 `TIMESTAMP(6) WITHOUT TIME ZONE`，SQLite 用 `TEXT`。`DATE` 在 MySQL/PostgreSQL 用 `DATE`、SQLite 用 `TEXT`；两种 Unix 存储在 MySQL/PostgreSQL 用 `BIGINT`、SQLite 用 `INTEGER`。SchemaDiffer 会区分 `DATE` 与日期时间，以及 MySQL/PostgreSQL 的小数秒精度。迁移已有秒级字段到 `TEXT_US` 或 `UNIX_MS` 时须先转换数据库值，不能只改注解。

所有时间落库前统一转为 UTC。`DATE` 截取的是 **UTC 日期**，不是原时区的墙上日期；按当地日历日存储时，请先在业务层转为该日 UTC 零点，或使用普通字符串字段。毫秒转换使用整数运算，支持负时间戳。非法日期、含时区或超过六位小数的存储文本，以及非整数 Unix 值都会抛出 `CastException`。Unix 输入必须落在 PHP 整数范围内，`UNIX_MS` 将日期时间转成存储值时也会检查该范围。

`displayFormat` 使用 PHP 日期格式，`displayTimezone` 默认 UTC，单独设置时区而不设置格式会被拒绝。展示配置不影响 INSERT/UPDATE/UPSERT、WHERE 绑定、关系键、脏跟踪或 `refresh()`。它只改变 `toArray()` 的对应值。未设置展示格式时，`toArray()` 仍返回存储表示。

自动 `#[CreatedAt]` / `#[UpdatedAt]` 同样支持这些存储。单实体和实体批量写入的自动值按声明提供微秒/毫秒；为保持同一批数组使用同一时刻，数组批量写入的缺省自动时间沿用整数秒。已有秒级模型不添加新常量即保持原行为。元数据缓存新增可选展示字段，旧格式缓存仍可导入。

### 可配置时间字段自动填充

自动维护时间戳必须显式标注 `#[CreatedAt]` 或 `#[UpdatedAt]`，与属性名或列名无关。未标注的 `created_at` 和 `updated_at` 是普通字段。支持 `int` 与 `DateTimeImmutable`：

```php
use Pixiaoka\Orm\Annotation\CreatedAt;
use Pixiaoka\Orm\Annotation\UpdatedAt;
use Pixiaoka\Orm\Annotation\Temporal;

#[Column]
#[CreatedAt]
public DateTimeImmutable $created_on; // 默认 UTC Y-m-d H:i:s

#[Column(name: 'modify_time')]
#[UpdatedAt]
public int $modify_time; // Unix 秒

#[Column]
#[CreatedAt]
#[Temporal(Temporal::UNIX)]
public DateTimeImmutable $created_unix; // 创建时间也可存 Unix 秒

#[Column]
#[UpdatedAt]
#[Temporal(Temporal::UNIX)]
public DateTimeImmutable $updated_unix; // 更新时间同样支持 Unix 秒
```

插入时填充两者，更新时只刷新更新时间。调用方显式修改过更新时间则不覆盖；创建时间不会在普通更新或 UPSERT 冲突更新中被覆盖。插入、批量插入和 UPSERT 都支持自动填充。每个角色只能声明一次、不能共用同一字段、不能标在主键上；不支持其他 PHP 类型。没有这些字段的模型无需配置。

模型生成器不会添加时间戳角色注解；需要自动维护时请手动添加。升级时，如果模型依赖旧的命名约定，请为相应属性补上注解以保留自动维护行为。

### 乐观锁：#[Version]

```php
use Pixiaoka\Orm\Annotation\Version;
use Pixiaoka\Orm\Exception\OptimisticLockException;

#[Column]
#[Version]
public int $revision;

try {
    $order->save(); // UPDATE 同时带完整主键与旧版本条件，数据库执行 revision = revision + 1
} catch (OptimisticLockException $e) {
    // 可读取 model / operation / expectedVersion；不会自动刷新、覆盖或重试。
    $order->refresh();
}
```

版本字段必须同时声明 `#[Column]`，类型是非空 `int`，每模型仅一个，不能兼任主键、生成列或自动时间字段。插入默认版本 `1`，显式 `0` 保留；负数与 `PHP_INT_MAX` 拒绝。删除同样带版本条件。影响行数不是 `1` 时抛异常，内存版本和快照不提前推进。无业务变化时不执行无意义的版本递增 UPDATE。不能手改版本属性绕过检查。

带 `#[Version]` 的模型不支持 Builder 条件 UPDATE/DELETE 或 UPSERT（包括冲突忽略），这些操作缺少逐实体旧版本快照。使用 `executeRaw()` 时，由调用方提供版本条件并通过影响行数检查冲突。写入后可重新查询或调用 `refresh()`。生成器只对非空、非主键、列名恰为 `version` 的 `int` 字段自动添加 `#[Version]`，其他字段名请显式添加。

### 软删除：#[SoftDelete]

```php
use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\SoftDelete;
use Pixiaoka\Orm\Annotation\Temporal;

#[Column]
#[SoftDelete]
#[Temporal]
public ?DateTimeImmutable $deleted_at = null;
```

软删除字段声明位于 Entity 模型类内部，必须同时有 `#[Column]`，类型为可空 `DateTimeImmutable`，且不能兼任主键、生成列、版本字段或自动时间字段；每个模型最多一个。`NULL` 表示未删除，时间统一使用秒级 UTC，单实体与批量软删除后的内存值与数据库刷新值一致。

```php
$visible = Article::query()->get();                    // 默认 deleted_at IS NULL
$all = Article::query()->withTrashed()->get();          // 包含回收站
$deleted = Article::query()->onlyTrashed()->get();      // 仅回收站

$article->delete();                                    // 软删除
$article->restore();                                   // 实体恢复
$article->forceDelete();                               // 实体物理删除

$n = Article::query()->where('tenant_id', 7)->delete();
$n = Article::query()->onlyTrashed()->where('tenant_id', 7)->restore();
$n = Article::query()->withTrashed()->where('id', 7)->forceDelete();
```

Builder 的 `delete()` 在声明软删除的模型上写时间戳，`restore()` 只恢复符合当前条件的已删除行，`forceDelete()` 才物理删除。默认 `delete()` / `forceDelete()` 不包含已软删除行，需要时用 `withTrashed()` 或 `onlyTrashed()` 明确范围。**软删除作用域或空 OR 分组不能代替显式 WHERE**：条件删除、恢复、物理删除都必须具有实际用户条件。空 `IN` 是恒假条件，可安全返回 0；空 `NOT IN` 是恒真条件，执行前必须确认目标范围。`restore()` / `forceDelete()` 对未声明软删除的模型会拒绝执行。批量写不触发实体钩子，必要时刷新已持有对象。

普通实体 `save()` 只会更新 `deleted_at IS NULL` 的行，不能复活已被其他连接软删除的记录；已软删除的实体必须显式 `restore()` 后才能普通保存或再次软删除。模型同时声明 `#[Version]` 时，单实体软删除、恢复和普通保存都检查原始版本并在成功后递增版本，物理删除也检查版本；冲突时抛 `OptimisticLockException`，实体字段、版本和原始快照不因失败被标记为成功。`#[Version]` 模型的 Builder 条件 UPDATE/DELETE/RESTORE 仍被拒绝，因为无法保持逐实体版本语义。

普通查询、关系加载、关系过滤与计数都应用目标模型的软删除范围。关系约束闭包中可显式调用 `withTrashed()` 包含目标回收站；软删除不是关联加载的额外全局功能开关，而是目标模型元数据的一部分。

## 3. 只读关系与预加载

### 声明关系

关系注解和查询类同名但命名空间不同，可使用别名避免冲突：

```php
use Pixiaoka\Orm\Annotation\BelongsTo;
use Pixiaoka\Orm\Annotation\HasMany;
use Pixiaoka\Orm\Relation\BelongsTo as BelongsToQuery;
use Pixiaoka\Orm\Relation\HasMany as HasManyQuery;

final class Customer extends Entity
{
    #[Column, PrimaryKey(generated: true)]
    public int $id;
    #[Column]
    public string $name;
    public static function table(): string { return 'customer'; }

    #[HasMany(target: Order::class, foreignKey: ['customer_id'])]
    public function orders(): HasManyQuery { return $this->makeRelation(); }
}

final class Order extends Entity
{
    #[Column, PrimaryKey(generated: true)]
    public int $id;
    #[Column]
    public ?int $customer_id = null;
    public static function table(): string { return 'order'; }

    #[BelongsTo(target: Customer::class, localKey: ['customer_id'])]
    public function customer(): BelongsToQuery { return $this->makeRelation(); }
}
```

关系方法必须是 public、无参数、非 static，并精确声明具体关系查询返回类型。`localKey` 属于当前模型，`foreignKey` 属于目标模型；省略一侧使用该侧主键。支持属性名/真实列名及复合键，键按数组位置对应，不允许重复或类型不匹配。

### 显式查询与预加载

```php
// 单独查询关系，不隐式修改源实体的 loadedRelation 状态。
$orders = $customer->orders()->get();
$latestPaid = $customer->orders()->query(
    Order::query()->where('status', 'paid')->orderBy('id', 'DESC'),
)->first(); // LIMIT 1

// 一次主查询 + 每层每个关系一次/多批独立 SELECT。
$customers = Customer::query()->with('profile', 'orders')->get();
$customers = Customer::query()->with([
    'orders' => fn ($q) => $q->where('status', 'paid'),
    'orders.customer',
])->get();

$customer->load('orders');
if ($customer->relationLoaded('orders')) {
    $orders = $customer->loadedRelation('orders');
}
```

`hasMany()` 的 `get()` 返回实体列表。`hasOne()` 和 `belongsTo()` 的 `get()` 返回实体或 `null`。三者的 `first()` 都返回实体或 `null`。`loadedRelation()` 在关系尚未加载时抛异常。源关联键未初始化时拒绝查询。含 `null` 的源键元组返回空结果，且不加入查询条件。主查询结果为空时跳过预加载。

预加载按完整的键元组分批绑定参数，避免把不同父记录的键列错误组合。数据库根据目标列的等值规则匹配关系，包括列的排序规则。同一行匹配多个父对象时，这些父对象在同一次关系加载中共享该行的实体实例。

显式关系查询保留用户排序，尚未按目标主键排序时追加目标主键升序决胜条件；`hasOne` 多候选记录与 `belongsTo` 非唯一目标键由同一规则稳定选择，`first()` 仍只取第一行。预加载依次补齐目标关联键和目标主键，用户排序仍在前；与完整主键重叠的关联键不会重复追加排序。关系注解同类重复或混合声明均在首次进入关系功能时抛 `MetadataException`；普通 CRUD 不扫描关系注解。预加载约束只允许 WHERE/OR 和排序，拒绝全局分页、投影、JOIN、GROUP/HAVING、UNION、派生表、DISTINCT、表别名、行锁和闭包内再次 `with/load`。`with()` 只能用于实体 `get()` / `first()`，不能被 `rows()`、`value()`、`count()` 或条件 UPDATE/DELETE 静默忽略。普通 `Builder::first()` 不自动补主键排序。

### 对象、事务和连接边界

- 关系不进入 `toArray()`、dirty tracking 或自动保存/删除；`save()` 保留关系，`refresh()` / `delete()` 清空。
- 普通 `query()` 返回独立副本；只有单次关系图按主键去重，嵌套反向关系可指向本次主查询父对象。
- 关系图全部加载成功后才安装关系。加载失败或事务回滚会恢复受影响的实体字段、原始值和关系。
- `load()` 为构建关系图而重新读取传入的实体时，会保留未保存的字段。已持久化的关联键变化后，依赖该键的旧关系会失效。加载成功后会安装相应的新关系。需要丢弃本地修改时，请调用 `refresh()`。
- 预加载是多条 SELECT，不是数据库原子快照；一致性要求高时放入事务并选择适当隔离级别。
- 实体以弱引用记录首次读取/持久化它的 Gateway。`discard()` 后重新登记同一个 Gateway，仍可继续保存、刷新和加载关系；切到另一个 Gateway 则拒绝隐式读写，应显式重查。实体数据库操作仍必须显式选择 Session。原 Gateway 已销毁时，数据库操作和 `toArray()` 会明确报错，不能自动绑定新连接；`loadedRelation()` 只读已加载内存且不查询，无需 Session。
- Gateway 通过弱引用跟踪存活实体。已加载的关系仍可持有相关实体。连接池每次借出需要完全隔离时，应创建新的 Gateway。归还连接前应解除 Session 绑定，并释放 Gateway 及外部持有的实体关系图引用。
- 当前不包含 `belongsToMany`、自动级联写入或属性懒加载；关联过滤和计数见下一节。

### 关联过滤与计数

```php
use Pixiaoka\Orm\Query\Builder;

$customers = Customer::query()
    ->whereHas('orders', fn (Builder $q) => $q->where('status', 'paid'))
    ->get();

$withoutPaid = Customer::query()
    ->whereDoesntHave('orders', fn (Builder $q) => $q->where('status', 'paid'))
    ->get();

$customers = Customer::query()
    ->whereRelation('orders', 'status', 'paid')           // 三参数：column = value
    ->get();
$customers = Customer::query()
    ->whereRelation('orders', 'amount', '>=', 100)       // 四参数：column operator value
    ->get();

$rows = Customer::query()
    ->withCount('orders') // orders_count
    ->withCount('orders', fn (Builder $q) => $q->where('status', 'paid'), 'paid_orders')
    ->orderBy('id')
    ->rows();

$rows = Customer::query()
    ->withCount(['orders', 'orders.customer']) // orders_count、orders_customer_count
    ->withCount('orders', fn (Builder $q) => $q->where('status', 'paid'), 'paid_orders')
    ->rows();
```

`whereHas()` 和 `whereDoesntHave()` 分别生成相关 `EXISTS` / `NOT EXISTS`，不会读取关联实体或设置 `loadedRelation()`。否定条件针对整个受约束集合：同时拥有 paid 和 new 订单的客户，不匹配“不存在 paid 订单”。点分路径逐层相关，闭包只约束末级，例如 `orders.customer` 只统计/筛选有对应 Customer 的 Order，NULL 外键和孤儿外键不计入。复合键按声明位置配对，自关联每层使用独立内部别名。

`whereRelation()` 是 `whereHas()` 的单字段快捷方式；三参数始终按等值处理，即使值看起来像 `IN`、`=` 等运算符。四参数可使用普通结构化比较、NULL、数组 IN/NOT IN 和 BETWEEN，值经过目标模型 Caster。直接父查询可为单基表并带表 alias、普通 WHERE/OR、排序、分页；JOIN/GROUP/HAVING/UNION/派生表/DISTINCT 父查询不支持。`_orm_relation_N` 是 ORM 内部关联别名，父表 alias 或关系涉及的真实表名与已分配内部别名冲突时会明确拒绝，避免同名引用静默错数。

`withCount()` 以相关 `COUNT(*)` 标量子查询添加原始输出列，返回原始结果，保持已加载关系，并避免 N+1 查询。默认别名是路径点替换为下划线再加 `_count`；相同路径可用不同别名重复计数，数组可声明多个路径和末级约束。最终输出名与默认模型列、显式投影或其他计数别名冲突会在构建 SQL 时拒绝。计数结果必须通过 `rows()`、`row()` 或 `value('orders_count')` 读取，不承诺 PDO 原始类型一定是 PHP int。

关联过滤和计数约束只允许结构化 WHERE/OR、嵌套关联过滤；支持属性名和真实列名，约束列由当前关系自动限定。不支持 whereRaw/Expression、任意普通 Builder 子查询、显式表前缀、投影、withCount、JOIN、GROUP/HAVING、UNION、派生表、DISTINCT、alias、排序、limit/offset、行锁或 with。闭包必须返回 `null` 或传入的同一个 Builder；不得在闭包或其中的 OR 分组内执行 get/first/rows/row/value/count/build/preview/update/delete 等终结操作。非法约束在任何 SQL 之前拒绝。

`whereHas()/whereDoesntHave()/whereRelation()` 可用于实体查询、原始行、父 COUNT 和条件 UPDATE/DELETE（仍遵守乐观锁等原有写入限制）；可与独立 `with()` 组合，过滤不会变成预加载约束。首版 `withCount()` 与关联过滤互斥，不能用于 `get()/first()/count()`、条件 UPDATE/DELETE 或 `with()`。普通 WHERE/OR 与计数的两种调用顺序均可；计数与 OR 分组内的关联过滤仍互斥。目标模型声明软删除时，关联过滤与计数默认只统计未删除目标，关系约束中可用 `withTrashed()` 显式放宽。这里不包含 `has()` 的数量比较、关联写入或多对多。

## 4. Active Record

### save() —— 智能插入/更新

`save()` 看 `new` 出来的走插入，`find` 出来的走更新。**不看主键值**。

```php
// 插入
$u = new User();
$u->name = '张三';
$u->age = 28;
$u->save();
// $u->id 已被回填

// 查询后更新
$u = User::find(['id' => 1]);
$u->age = 29;
$u->save();  // UPDATE —— 只改变了的字段

// 删除后重新插入
$u = User::find(['id' => 1]);
$u->delete();
$u->save();  // 重新 INSERT
```

### fromArray() —— 构造未持久化实体

```php
// 支持 PHP 属性名与真实数据库列名，也可混用。
$user = User::fromArray([
    'name' => '张三',
    'age' => '28',
]);

// 默认拒绝未知键；true 只跳过未知键。
$user = User::fromArray($requestData, ignoreUnknown: true);

$user->isNew(); // true
$user->save();  // 在显式 Session 中走正常 INSERT 路径。
```

`fromArray()` 通过 `new static()` 调用普通构造器。输入未提供的字段保留构造器设置的默认值和未初始化状态。返回实体没有 Gateway 绑定，原始值快照为空。构造本身不需要活跃 Session，不执行数据库操作，也不触发生命周期钩子；之后调用 `save()` 仍需 Session，并遵循正常插入规则、回填生成键。

仅接受带 `#[Column]` 的字段，可使用 PHP 属性名或真实列名。普通属性、关系方法和内部 `orm*` 状态均属于未知键。非字符串键、同一字段同时通过属性名和列名出现，一律抛出 `InvalidArgumentException`，即使值相同或已启用 `ignoreUnknown` 也不例外。未知键默认抛错；`ignoreUnknown: true` 只跳过未知键，不放宽其他校验。

所有已接受字段都经过与数据库水合相同的严格 Caster 转换，支持标量、数组/JSON、时间存储值、backed enum、Decimal、Castable、nullable 字段以及目标值对象的直接传入；转换失败继续抛出 `CastException`。必须完成全部键解析、重复字段检查和转换后，才会统一写入属性。模型构造器须与基础 Entity 构造器兼容，通常应是公开无参构造器。

对于未配置自定义时间展示格式的字段，`toArray()` 使用真实列名和存储标量表示，可再传给 `fromArray()`。自定义 `displayFormat` 只用于展示，不保证能作为对应存储格式逆向解析。未绑定 Gateway 的实体调用 `toArray()` 时仍需 Session，这与直接 `new` 出来的实体一致。

### insert() —— 强制插入

```php
$u = new User();
$u->name = '李四';
$u->insert(); // 只在 isNew=true 时可用

$u->insert(); // ❌ IdentityException:"User is already persisted and cannot be inserted again"
```

### delete() —— 删除

```php
$u = User::find(['id' => 5]);
$u->delete(); // 返回 void；受影响行 !== 1 时抛异常

$u->delete(); // ❌ IdentityException:"User is not persisted and cannot be deleted"
```

### find() —— 按主键查找

提供有效主键时，每次查找都执行 SELECT，返回新实体或 `null`。参见[实体读取与跟踪](#11-实体读取与跟踪)。

```php
// 代理键
$u = User::find(['id' => 42]);

// 复合主键 —— 必须给全
$item = OrderItem::find(['order_id' => 10, 'sku' => 'ABC']);

// 少给一列不会发 SQL，直接拒绝
OrderItem::find(['order_id' => 10]); // ❌ IdentityException
```

### toArray() —— 导出

```php
$u = User::find(['id' => 1]);
print_r($u->toArray());
// ['id' => 1, 'name' => '张三', 'age' => 29, 'created_at' => 1700000000, 'updated_at' => 1700000000]
```

### refresh() —— 重新从数据库读

```php
$u = User::find(['id' => 1]);
// ... 其他进程改了 ...
$u->refresh(); // 重新 SELECT，覆盖所有字段
```

## 5. 查询构建器

### 基础查询

```php
use app\model\User;

// 条件查询
$users = User::query()
    ->where('age', 28)
    ->whereOp('name', 'LIKE', '张%')
    ->get();

// 单条
$user = User::query()
    ->where('name', '张三')
    ->first();

// 计数
$count = User::query()
    ->where('age', 28)
    ->count();

// 克隆复用：两个 Builder 的查询结构互不影响。
$adults = User::query()->whereOp('age', '>=', 18);
$firstPage = (clone $adults)->orderBy('id')->limit(20);
$admins = (clone $adults)->where('role', 'admin');
```

`clone` 会递归隔离 WHERE/OR、子查询、JOIN、UNION、派生表、排序和分页等 ORM 查询状态；`first()`、`row()`、`value()` 与复杂 `count()` 也通过克隆避免污染原查询。绑定值中的 `DateTimeImmutable`、枚举、Decimal 等业务对象不克隆，调用方应避免修改共享的可变值对象。内部 `QueryState`、SQL/关系编译器不是公共扩展接口，流式 Builder 才是稳定使用入口。

### SQL 调试预览：preview()

```php
$query = User::query()
    ->where('name', "O'Reilly")
    ->whereOp('age', '>=', 18)
    ->orderBy('id')
    ->limit(20);

// 所有预览终结方法均返回 SQL 字符串，不查询数据库、不触发实体钩子。
echo $query->preview()->get();
echo $query->preview()->first();   // 仅在预览克隆上添加 LIMIT 1
echo $query->preview()->count();

// 原始行与标量查询遵循对应真实方法的结构校验。
echo $query->preview()->rows();
echo $query->preview()->row();
echo User::query()->select('name')->where('id', 7)->preview()->value();

// 条件写也只生成诊断文本；仍拒绝无 WHERE、主键更新、非法增量等操作。
echo User::query()->where('id', 7)->preview()->update(['name' => 'next']);
echo User::query()->where('id', 7)->preview()->increment('age', 1, ['name' => 'next']);
echo User::query()->where('id', 7)->preview()->decrement('age');
echo User::query()->where('id', 7)->preview()->delete();

// 软删除模型：delete() 预览 UPDATE，restore() 自动限定 onlyTrashed，forceDelete() 预览 DELETE。
echo Article::query()->where('id', 7)->preview()->delete();
echo Article::query()->where('id', 7)->preview()->restore();
echo Article::query()->onlyTrashed()->where('id', 7)->preview()->forceDelete();
```

`preview()` 持有 `clone $this`，因此 `first()`、`restore()` 等操作不会改变原 Builder 的 `limit` 或 `softDeleteMode`。带 `with()` 的 `get()` / `first()` 只返回主查询 SQL，不伪造预加载子查询。`rows()`、`row()`、`value()`、`count()` 保留真实终结方法的校验；`#[Version]` 模型的条件写预览仍会被拒绝，非软删除模型不能预览 `restore()` / `forceDelete()`，关系约束闭包内也不能调用预览终结操作。

插值使用词法状态机，只替换真正的命名参数，跳过成对引号、注释、PostgreSQL dollar-quoted 字符串和 `::type`。布尔值按当前驱动输出，非有限浮点数与缺失参数会被拒绝；字符串中的 NUL、换行、制表符等控制字符会显示为 `\0`、`\n`、`\t` 等可读转义，MySQL 字符串还会转义反斜杠。

**仅用于调试查看，不可把返回字符串直接拼接执行；实际读写仍应使用原来的参数化 Builder 方法。输出包含参数明文，写日志、上报异常或分享截图时必须脱敏。**

### 可用条件方法

```php
->where('column', $value)                     // column = :value；null 自动转为 IS NULL
->whereOp('column', '>', 10)                  // column > 10
->whereOp('column', '!=', null)               // column IS NOT NULL
->whereOp('column', 'BETWEEN', [1, 5])        // 两个参数
->whereNull('column')                         // column IS NULL
->whereNotNull('column')                      // column IS NOT NULL
->whereIn('column', [1, 2, 3])               // column IN (1,2,3)
->whereNotIn('column', [])                    // 空 IN 恒假；空 NOT IN 恒真
```

### OR 条件

```php
// (age < 18 OR age > 60) AND city = '北京'
$users = User::query()
    ->orGroup(fn($q) => $q->whereOp('age', '<', 18)->whereOp('age', '>', 60))
    ->where('city', '北京')
    ->get();
```

### 排序和分页

```php
$users = User::query()
    ->whereOp('age', '>=', 18)
    ->orderBy('created_at', 'DESC')
    ->limit(20)
    ->offset(0)
    ->get();
```

## 6. 复杂查询

### 6.1 结果类型

`get()` / `first()` 只返回完整实体。自定义投影、JOIN、聚合、GROUP/HAVING、UNION、派生表的结果必须走：

- `rows()`：数组列表；
- `row()`：一行数组或 `null`；
- `value()`：第一个字段或指定字段的标量。

查询部分列时请读取原始数组。数组保留数据库返回值，无需水合为实体，也不会自动转换为 `Decimal`、`DateTimeImmutable` 等 PHP 对象。

### 6.2 投影、JOIN 和表别名

```php
use Pixiaoka\Orm\Query\JoinClause;

$rows = Order::query()->alias('o')
    ->selectAs('o.sku', 'order_sku')
    ->selectAs('t.label', 'tag_label')
    ->leftJoin('order_tag', 't', fn (JoinClause $j) => $j
        ->on('o.id', '=', 't.order_id')       // 列对列，标识符校验并引用
        ->where('t.label', '=', 'paid'))      // ON 中的绑定参数
    ->where('o.user_id', 7)
    ->rows();
```

`join()` / `innerJoin()` / `leftJoin()` / `rightJoin()` 使用结构化 ON。无 ON 的特殊连接必须显式 `joinRaw($sql, $params)`。JOIN 不带 select 时默认只返回基表的完整列；仍建议使用 `selectAs()` 并调用 `rows()`。

基表模型字段的 WHERE/IN/BETWEEN/SET 值会复用模型 Caster，支持属性名和真实列名。带 `alias.column` 的字段不自动推断其他表模型，应传数据库标量或用 raw 条件。

### 6.3 聚合、DISTINCT、GROUP BY / HAVING

```php
$stats = Order::query()
    ->select('user_id')
    ->aggregate('COUNT', '*', 'orders')
    ->aggregate('SUM', 'qty', 'total_qty')
    ->aggregate('AVG', 'qty', 'average_qty')
    ->aggregate('MIN', 'qty', 'min_qty')
    ->aggregate('MAX', 'qty', 'max_qty')
    ->groupBy('user_id')
    ->having('SUM(qty)', '>=', 10)
    ->rows();

$sum = Order::query()->aggregate('SUM', 'qty')->value();
$users = Order::query()->select('user_id')->distinct()->count();
```

聚合函数只允许 COUNT/SUM/AVG/MIN/MAX。结构化 HAVING 仅接受标识符或上述聚合表达式；复杂条件使用参数化 `havingRaw()`。

`count()` 表示查询结果行数，复杂查询会包裹派生 SELECT 后使用 `COUNT(*)`；`count('column')` 表示对应输出列的非 NULL 值数量，不能静默替换为 `COUNT(*)`。简单基表查询可直接统计模型列；无 JOIN/GROUP/HAVING/UNION/派生表且只有一个结构化输出列或别名的复杂查询，也可统计该列（包括 DISTINCT）。其他复杂 `count(column)` 会抛出 `LogicException`，请改用 `count()` 获取结果行数，或显式 `aggregate()` 表达需要的列聚合语义。

### 6.4 子查询与派生表

```php
$paid = OrderTag::query()->select('order_id')->where('label', 'paid');
$rows = Order::query()->whereIn('id', $paid)->rows();

$max = Order::query()->aggregate('MAX', 'qty');
$row = Order::query()->whereOp('qty', '=', $max)->row();

$exists = OrderTag::query()->select('order_id')
    ->whereRaw('order_tag.order_id = order.id')
    ->where('label', 'paid');
$rows = Order::query()->whereExists($exists)->rows();

$top = Order::query()->selectAs('user_id', 'uid')->selectAs('qty', 'amount');
$rows = Order::query()->select('uid')->from($top, 'ranked')
    ->whereOp('amount', '>', 5)->rows();
```

标量和 IN 子查询必须显式且仅输出一列。每个 `withCount()` 投影都计入列数。EXISTS 可以输出多列。子查询、派生表与 UNION 不允许携带行锁；子查询必须与父查询来自同一个 `EntityGateway`，防止 SQL 和参数在错误连接上执行。

### 6.5 UNION / UNION ALL

```php
$first = Order::query()->selectAs('sku', 'name')
    ->where('user_id', 7)->orderBy('id')->limit(1);
$second = Order::query()->selectAs('sku', 'name')
    ->where('user_id', 8)->orderBy('id', 'DESC')->limit(1);

$rows = $first->unionAll($second)
    ->orderBy('name', 'DESC')   // 整个 UNION 的顶层排序
    ->limit(10)                 // 整个 UNION 的顶部分页
    ->rows();
```

各分支必须返回相同数量且同名的输出列，请使用 `select()/selectAs()` 或带别名的 `aggregate()`。`union()` 前的局部分页属于首分支；分支自己的 `orderBy()/limit()/offset()` 由 Builder 按 SQLite/MySQL/PostgreSQL 方言包裹。嵌套 UNION 可作为派生表或单列子查询；复杂 raw UNION 请使用 `queryRaw()`。

### 6.6 公用表表达式（CTE）

```php
$paidTotals = Order::query()->select('user_id')
    ->aggregate('SUM', 'qty', 'total')
    ->where('status', 'paid')->groupBy('user_id');

$query = Order::query()->withCte('paid_totals', $paidTotals)
    ->fromCte('paid_totals')->select('user_id', 'total')
    ->whereOp('total', '>', 10);

$total = $query->count();
$rows = $query->orderBy('total', 'DESC')->orderBy('user_id')->limit(20)->rows();
```

`withCte()` 声明非递归 SELECT，并保存同一 `EntityGateway` 下的 Builder 快照。多个定义按依赖顺序添加。`fromCte()` 可以引用当前或外层作用域内已定义的 CTE，也可以用 `join()` / `leftJoin()` 按名称重复引用。同一作用域中的名称不区分大小写，不得遮蔽外层 CTE 或作用域内隐式读取的模型表。

CTE 输出使用 SQL 列名和数据库标量值。软删除模式应在读取基表的 CTE 定义里设置。从 CTE 取结果使用 `rows()`、`row()`、`value()` 或 `count()`。`count()` 保留 CTE 定义，去掉外层排序和分页。`count($column)` 沿用复杂查询的输出列限制。`preview()` 与实际执行共用编译器。UNION 分支从 CTE 读取时需要显式声明输出列。

结构化 API 只支持 SELECT，CTE 查询不支持行锁。递归 CTE、写入型 CTE 和数据库专有子句可用下面的参数化 Raw SQL。

### 6.7 Raw SQL：递归 CTE、窗口函数和专有表达式

```php
$rows = Order::queryRaw(
    'WITH RECURSIVE seq(n) AS (
        SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < :last
     ) SELECT n FROM seq',
    ['last' => 10],
);

$rows = Order::query()
    ->selectRaw('qty * :factor AS score', ['factor' => 2])
    ->whereRaw('qty > :minimum', ['minimum' => 3])
    ->orderByRaw('id + :offset', ['offset' => 0])
    ->rows();
```

Raw 是**受信任的开发者 SQL**，不是用户输入拼接接口：

- 只接受命名占位符，参数名和 SQL 实际使用必须完全一致；
- 缺参、多参、`?` 占位符、数组/对象参数均抛异常；
- 字符串、双引号、反引号、行注释、块注释中的伪参数会被跳过；
- PostgreSQL `value::type` 类型转换不会误识别为参数；
- PostgreSQL `$$...$$` / `$tag$...$tag$` dollar-quoted 文本中的 `:name`、`?` 不识别为参数；`PdoConnection` 会在交给 `pdo_pgsql` 前将其转换为等价的转义字符串字面量，避免 PDO 驱动误读伪参数，返回文本保持原样；
- 同一参数重复出现时，每次构建独立分配唯一的 `qN`；
- `Order::raw($sql, $params)` 创建可复用 Expression；不可再重复传参数；
- `queryRaw/queryOneRaw` 返回数组；`executeRaw` 返回受影响行数，不自动 hydrate。

原生 SQL 会绕过实体跟踪和生命周期钩子。写入后可重新查询，或对仍有对应行的实体调用 `refresh()`。

## 7. 条件 UPDATE / DELETE、UPSERT 与行锁

### 7.1 条件批量写入

```php
$affected = Order::query()->where('user_id', 7)->update(['qty' => 10]);
$affected = Order::query()->whereIn('id', [1, 2])->delete();
```

必须有 WHERE。空 IN 仍保留为恒假条件，不会退化为全表写。空 SET、主键修改、JOIN/GROUP/HAVING/UNION/投影/排序/分页/锁均拒绝。允许影响 0 行。

PostgreSQL/SQLite 使用 `DELETE ... RETURNING` 读取实际删除的主键。MySQL 先在当前 Gateway 跟踪的存活实体中查找匹配的主键，再执行 DELETE。各数据库都按模型 Caster 规范化主键，并将精确模型类和主键匹配的存活实例标为未入库。条件 UPDATE 或 UPSERT 后，可重新查询或调用 `refresh()` 读取当前值。批量写不触发生命周期钩子。

MySQL 预查与外部并发写之间不提供跨 Session/进程的一致性保证，`isNew()` 状态也不是分布式锁。需要严格并发一致性时，请使用事务、数据库约束和行锁。

### 7.2 字段原子自增 / 自减

```php
$affected = Order::query()->where('id', 1)->increment('qty');              // qty = qty + 1
$affected = Order::query()->where('id', 1)->decrement('qty', 2);          // qty = qty - 2
$affected = Order::query()->where('id', 1)->increment('qty', 3, [
    'updated_at' => time(),                                                // 在同一条 UPDATE 中更新
]);
```

`increment()` 和 `decrement()` 使用一条参数化 SQL UPDATE 完成数据库原子运算，返回受影响行数。`$column` 支持模型属性名或真实列名，必须解析为非主键的 `int` 或 `float` 字段。`$amount` 必须是大于 0 的有限数值；int 字段只接受 int 步长，避免小数被静默截断。`$extra` 沿用 `update()` 的字段解析、主键保护和 Caster 类型转换，不能通过属性名或真实列名再次包含目标列。

这两个方法与条件 `update()` 具有相同的 WHERE 和可写查询限制，保留软删除默认作用域，也可显式使用 `withTrashed()`。声明 `#[Version]` 的模型会被拒绝，因为批量增减无法保证逐实体版本语义。已持有的实体保留原字段值。可重新查询或调用 `refresh()` 读取更新后的值。增减操作绕过生命周期钩子。

### 7.3 跨方言 UPSERT

```php
Order::upsert($values);                    // 默认主键冲突，更新其余输入字段
Order::upsert($values, ['qty']);           // 只更新 qty，并自动维护 updated_at
Order::upsert($values, []);                // 冲突时忽略
Order::upsert($values, ['qty'], ['key']);  // 显式冲突键
```

- PostgreSQL/SQLite：`ON CONFLICT (...) DO UPDATE/DO NOTHING`；
- MySQL：`ON DUPLICATE KEY UPDATE`；
- 默认冲突键为模型主键，冲突键必须包含在输入中；
- `$updateColumns` 为 `null`（默认）时，从 `$values` 提供的普通字段推导更新列，排除冲突键、生成列和自动时间字段。没有可更新字段时抛出 `InvalidArgumentException`。要忽略冲突请传 `[]`。
- 插入时按模型声明的类型和存储格式填充缺失的自动时间字段。
- `$updateColumns=['qty']` 等冲突更新也会维护已配置的 `updated_at`，并采用显式传入的时间值。传 `[]` 时保留现有行的时间戳。
- 未提供的非空字段提前拒绝，不会自动猜测 PHP 属性默认值或数据库 `DEFAULT`，请显式传值；
- 字段值复用模型 Caster；返回受影响行数，不承诺回填 ID，不触发实体钩子。

**MySQL 不能指定 conflict target，会响应任意唯一键冲突**。`$conflictColumns` 在 MySQL 只负责输入完整性校验，不会把 SQL 限制为指定索引。代理生成键只有显式作为冲突键时才允许写入。

### 7.4 行锁

```php
Order::transaction(function (): void {
    $order = Order::query()->where('id', 1)->forUpdate()->first();
    // 在事务内修改并保存
});

$shared = Order::query()->where('id', 1)->forShare()->first();
```

PostgreSQL/MySQL 支持 `FOR UPDATE/FOR SHARE`，Builder 按各自语法放置锁与分页子句。SQLite 不支持，执行时明确抛异常，不能静默忽略。通常应在事务内使用；子查询、派生表、UNION 和条件写不允许携带行锁。

## 8. 批量插入

```php
// 数组方式
User::insertAll([
    ['name' => 'A', 'age' => 20],
    ['name' => 'B', 'age' => 25],
]);

// Entity 对象方式（会触发钩子）
$a = new User(); $a->name = 'A'; $a->age = 20;
$b = new User(); $b->name = 'B'; $b->age = 25;
User::insertAll([$a, $b]);
// $a、$b 的 created_at 被填充，状态变为 persisted
```

数组与 Entity 可以混批，SQL 保留输入行序，每块最多 500 行，并同时受 65535 个绑定参数上限约束。首条 INSERT 前会完成整批可预知检查：未知数组字段、属性名/真实列名或别名重复赋值、缺失必填值、错误提供生成主键、类型转换、实体模型/新旧状态/Gateway 归属、自动时间与版本默认值、前置钩子、钩子执行后的最终值和版本校验。数组显式 `null` 会按字段的可空性处理，不被误判为缺失；失败批次不会提前回填主键或发布实体。

所有分块自动共享一个事务，调用方已有事务时嵌套为 SAVEPOINT。后续分块 SQL 失败会明确回滚本批已执行的前置分块。只有回滚成功才恢复实体状态。结果未知时保留异常并禁止复用连接。MySQL 的 DDL 隐式提交可能导致结果未知。

`beforeSave()` 和 `beforeInsert()` 可以补齐必填字段，每个实体各执行一次。常规批次会在全部 INSERT 成功后回填生成键，并执行 `afterSave()` / `afterInsert()`。预检失败时，前置钩子作出的修改和已自动填充的字段可能保留。写入或后置钩子失败时，数据库成功回滚后才恢复跟踪的实体状态。模型字段以外的业务属性和外部副作用由调用方负责。

模型同时包含可写字段和生成键时，包含实体的多行批次要求连接支持 `INSERT ... RETURNING`。使用 MySQL 时，可在事务中逐行 `save()`。如果不需要回填 ID，也可传入纯数组批次。

模型仅映射一个生成主键时，SQLite、MySQL 和 PostgreSQL 上的 `save()` 与 `insertAll()` 都可插入数据库默认值行。例如 `Ticket` 只映射生成主键时，`Ticket::insertAll([[], new Ticket()])` 会插入两行。整批共用一个事务，每行执行一条 INSERT。SQLite/PostgreSQL 使用 `DEFAULT VALUES`，MySQL 使用 `() VALUES ()`。实体行在对应 INSERT 成功后回填 ID 并调用后置钩子，数组行无需在内存回填。

## 9. 事务

```php
User::transaction(function () {
    $a = new User();
    $a->name = '付款方';
    $a->save();

    $b = new User();
    $b->name = '收款方';
    $b->save();
});

// PdoConnection：嵌套层使用真实 SAVEPOINT。
User::transaction(function () {
    // 外层原生事务。
    try {
        User::transaction(function () {
            // SAVEPOINT sp_2；异常回滚只撤销这一层。
            throw new DomainException('撤销内层写入');
        });
    } catch (DomainException) {
        // 内层回滚已成功时，外层可以继续写入并最终提交。
    }
});
```

`PdoConnection` 实现 `ManagedConnection`：深度 1 执行 PDO 原生 begin/commit/rollback；深度 2 及以后执行 `SAVEPOINT sp_N`、`RELEASE SAVEPOINT sp_N`、`ROLLBACK TO SAVEPOINT sp_N` 后释放保存点。内层释放不是独立提交，最外层回滚仍会撤销全部工作。不要在此适配器上混用未受管的 `$pdo->beginTransaction()`，混用会被拒绝。

每层 SAVEPOINT 保存独立的实体状态和跟踪身份快照。内层回滚恢复该层首次读取、修改或插入的对象，外层事务可继续；最外层回滚恢复整链基线。只实现旧 `Connection` 的装饰器不强制实现 `ManagedConnection`，其嵌套 `transaction()` 仍复用外层回调，不提供独立保存点回滚；这是兼容路径，不应据此推断 `PdoConnection` 的行为。

`Session::discard()` 对受管连接调用整链 `forceRollback()`，不是只回滚当前 SAVEPOINT。即使作用域在嵌套事务中提前退出，也不能把还有未确认结果的连接归还连接池。

最外层事务回滚会恢复当前 Gateway 跟踪的存活实体的持久化字段、未初始化状态、`isNew()`、原始快照、版本和已加载关系，包括事务内首次从数据库读取的对象。主键相同的多个对象回滚后仍是独立实例。回滚后，已有对象可继续保存，已回滚的插入操作可以重试。

新插入行的重复查询副本在回滚后也会失效，不能利用已读取的生成主键绕过插入保护。删除旧行后重插：若数据库复用旧主键，重插对象和查询副本恢复旧行基线；若分配新主键，则按事务新增行失效。非 `#[Column]` 业务属性和钩子的外部副作用不在恢复范围。

只有数据库确认回滚成功，才恢复内存并透传业务异常。begin 返回 `false` 或抛异常、commit 失败、rollback 失败都按结果未知处理，抛 `TransactionException`；不能假定物理事务没有开始或提交。异常公开 `operation`（`begin` / `commit` / `rollback`）、`businessException` 和 `previous`。commit 失败不会被后续 rollback 失败覆盖；commit 已尝试后即使 rollback 成功也不恢复内存。

事务结果未知后，禁止在原 `Connection` 上继续查询、写入、事务或通过另一个 Gateway/`Session::use()` 复用。必须丢弃连接、Gateway 和关联实体；`Session::discard()` 仍允许解除失败 Session。驱动 begin 之前的连接所有权冲突是确定的 `LogicException`，不会毒化连接。

当前上下文的同名会话有未结束事务时，`Session::use()` / `Session::scope()` 的隐式换绑会直接抛 `LogicException`，即使传入同一个 Gateway 也一样；不执行回滚、不清理事务状态、不释放连接所有权，原 Session 保持不变。必须先显式 `Session::discard()` 并处理回滚结果，不能把换绑当成静默清理事务的方式。

## 10. 生命周期钩子

在 Entity 子类中覆盖钩子方法，实现业务逻辑：

```php
final class Order extends Entity
{
    // ... 字段定义 ...

    public function beforeInsert(): void
    {
        $this->order_no = date('YmdHis') . random_int(1000, 9999);
    }

    public function beforeSave(): void
    {
        if ($this->amount <= 0) {
            throw new \InvalidArgumentException('金额必须大于 0');
        }
    }

    public function afterDelete(): void
    {
        // 清理关联数据、发送通知等
    }
}
```

可用钩子（全部 `public function`）：

| 钩子 | 触发时机 |
|------|---------|
| `beforeSave()` | insert 或 update 之前 |
| `afterSave()` | insert 或 update 之后 |
| `beforeInsert()` | 仅 insert 之前 |
| `afterInsert()` | 仅 insert 之后 |
| `beforeUpdate()` | 仅 update 之前 |
| `afterUpdate()` | 仅 update 之后 |
| `beforeDelete()` | delete 之前 |
| `afterDelete()` | delete 之后 |

## 11. 实体读取与跟踪

每次调用 `find()` 都会按主键执行 SELECT，查到对应行时水合为新实例。多次调用 `Builder::get()` 或查询关系也会各自水合。读取遵循当前连接和事务可见的数据库状态。要原地更新已持有的实体并丢弃本地字段修改，请调用 `refresh()`。

```php
$a = Asset::find(['user_id' => 1, 'key' => 'x']);
$b = Asset::find(['user_id' => 1, 'key' => 'x']);
// 如果该行存在，$a !== $b。
```

- 同一次预加载关系图可按模型和主键共享同一实例。
- Gateway 通过弱引用跟踪存活的实体，用于事务回滚和标记已删除实体。跟踪按 Gateway 和精确模型类隔离，不参与提供查询结果。
- 应用有热点读缓存需求时，可在 Repository 层缓存 DTO 或快照，并自行定义过期和失效规则。
- 要读取原生 SQL 写入后的数据，请重新查询，或对仍有对应行的实体调用 `refresh()`。PDO 执行新查询时可以复用预处理语句。参见[语句缓存](#语句缓存)。

## 12. 脏跟踪

`save()` 做更新时只生成变了字段的 SET 子句。比较的是 `markPersisted()` 时刻的快照和当前值。标量、null 与同一对象引用走严格相等快路径；对象值不同引用时，经 Caster 规范化到数据库表示再比较，不使用受瞬态属性影响的宽松对象比较。

```php
$u = User::find(['id' => 1]); // 此时快照：age=28, name='张三'
$u->age = 29;
$u->save();
// SQL: UPDATE user SET age = :set_age WHERE id = :pk_id
// 不会写 name —— 因为它没变

$invoice->amount = new Money($invoice->amount->cents);
$invoice->save(); // 等值 Money 新实例：无 UPDATE，也不递增版本
```

自动 `updated_at` 与关系预加载刷新使用同一语义。未发生字段变化时，不会仅为递增 `#[Version]` 执行 UPDATE；值对象的内部非持久化属性不应影响判断。

## 13. 主键规则

| 规则 | 说明 |
|------|------|
| 代理键 | `#[PrimaryKey(generated: true)]`，恰好 1 个，插入后回填 |
| 自然键 | `#[PrimaryKey(order: N)]`，可复合，调用方必须提供 |
| 不混用 | 一个模型不能同时有 generated 和 order |
| 键值边界 | `0`、`""`、`false` 都是合法键值；`null` 不可作为主键 |
| 身份完整 | 任何按主键操作缺少任意一列都会拒绝，不发 SQL |
| 身份稳定 | 实体持久化后保持每个主键字段不变 |

已持久化实体的任意主键字段被修改后，`save()`、`delete()`、`forceDelete()`、`restore()`、`refresh()` 和 `load()` 预加载都会因身份不一致抛出 `IdentityException`。前置钩子必须保留主键，写入才能继续。后置钩子在写入之后运行，钩子抛异常时 SQL 可能已经成功。需要写入和钩子一同成功或回滚时，请使用显式事务。

## 14. 独立模型生成器

`pixiaoka/orm` 自带数据库结构读取和模型生成能力，不依赖 webman。生成器只连接调用方明确给出的数据库，并且只向 `--dir` 指定的目录写入模型。

```bash
# SQLite
vendor/bin/pixiaoka-orm generate \
    --dsn='sqlite:/absolute/path/app.sqlite' \
    --dir='/absolute/path/app/model/orm' \
    --namespace='App\\Model\\Orm'

# MySQL；PostgreSQL 将 dsn 换成 pgsql:host=...;port=5432;dbname=...
vendor/bin/pixiaoka-orm generate \
    --dsn='mysql:host=127.0.0.1;port=3306;dbname=app;charset=utf8mb4' \
    --user=app --password=secret \
    --dir='/absolute/path/app/model/orm' \
    --namespace='App\\Model\\Orm' \
    --prefix=pc_ --force pc_order pc_order_item
```

- `--dsn`、`--dir`、`--namespace` 必填，`--user` / `--password` 按驱动需要传入；也可用 `ORM_DB_USER`、`ORM_DB_PASSWORD` 环境变量避免在进程参数中暴露密码。
- 带值选项同时支持 `--name=value` 与 `--name value`；缺值、重复选项、未知选项会明确报错并返回非零状态。
- 不传表名生成全部用户表；传入一个或多个表名则只处理这些表。
- `--prefix` 只剥离类名前缀，`table()` 仍返回完整真实表名。
- 默认不覆盖已有文件；`--force` 才允许覆盖。
- 支持自增单列主键、复合自然主键、字段可空性、标量默认值和常见数据库类型映射。
- 无主键表会被拒绝；批量生成先渲染校验全部表，再创建目录和写文件，避免留下部分输出。
- `CURRENT_TIMESTAMP` 等数据库动态表达式、`NULL` 和对象类型默认值不会生成非法 PHP 属性初始化代码；由插入流程或数据库负责赋值。
- 无默认值的非空标量使用合法零值，可空属性保留未初始化以区分未赋值和显式 `null`。
- 默认值按方言处理：MySQL 元数据为已解码文本，SQLite/PostgreSQL 为 SQL 字面量；PostgreSQL `E'...'` 单独解析转义，不折叠普通字符串反斜杠。
- SQLite 的 `datetime`/`timestamp` 和 PostgreSQL 的 `timestamp without time zone` 在类型无精度后缀时生成 `DateTimeImmutable` 与 `#[Temporal]`。PostgreSQL 的 `timestamp(p) without time zone` 在 `p` 为 0 至 6 时生成 `DateTimeImmutable` 与 `#[Temporal(Temporal::TEXT_US)]`。`DATE`、`TIME`、带时区的时间戳以及 MySQL 的 `datetime`/`timestamp` 生成 `string`。
- 表和列名采用受限标识符策略，防止数据库标识符或生成代码被注入；不支持的名称应显式检查、改名，不能通过拼接 SQL 绕过。
- 生成目录必须位于明确的业务目录中，不能把根目录或当前工作目录作为输出位置。

例如 `pc_order` 在 `--prefix=pc_` 下生成 `Order.php`：

```php
<?php

declare(strict_types=1);

namespace App\Model\Orm;

use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\PrimaryKey;
use Pixiaoka\Orm\Entity;

final class Order extends Entity
{
    #[Column]
    #[PrimaryKey(generated: true)]
    public int $id;

    #[Column]
    public string $order_no = '';

    public static function table(): string
    {
        return 'pc_order';
    }
}
```

公开 PHP API 可直接用于自己的生成工具：

```php
use Pixiaoka\Orm\ModelGenerator;
use Pixiaoka\Orm\Schema\SchemaInspector;
use Pixiaoka\Orm\Schema\TypeMapper;

$generator = new ModelGenerator($pdo, new TypeMapper());
$result = $generator->generate(
    directory: '/absolute/path/generated-models',
    namespace: 'App\\Model',
    prefix: 'pc_',
    force: false,
    tables: ['pc_order'], // [] 表示全部用户表
);
// 两个键都是表名 => 目标文件路径：
// ['generated' => ['pc_order' => '/.../Order.php'], 'skipped' => []]

$tableSchema = (new SchemaInspector($pdo))->table('pc_order');
$code = $generator->render($tableSchema, 'App\\Model'); // 只返回代码，不写文件
```

`ModelGenerator::__construct(PDO $pdo, ?TypeMapper $types = null)`；`generate()` 参数如上，返回 `array{generated: array<string, string>, skipped: array<string, string>}`；`render(TableSchema $table, string $namespace, ?string $class = null): string` 可单独渲染已读取的表元数据。

webman 的 `orm:gen` 只负责读取框架配置并调用同一库内 API，不包含另一套 Schema 读取或代码渲染实现。可运行 `php webman orm:gen [tables...]`，使用 `--connection`、`--dir`、`--namespace`、`--prefix`、`--force`；app 外目录必须显式指定 `--namespace`。

生成器会拒绝不安全的数据库标识符、非法命名空间、根目录/当前目录等不明确输出位置，以及无法写入的目标文件。生成模型继承 `Pixiaoka\Orm\Entity`，使用 `#[Column]`、`#[PrimaryKey]`；自增单列主键使用 `generated: true`，复合主键保留数据库声明的列顺序。

默认值边界：PHP 8.3 不允许对象作为属性默认值，因此 Decimal、DateTime 和数据库动态表达式不会被生成为非法初始化代码；无法无损静态表达的默认值不会写入 PHP 属性。PostgreSQL 的 Unicode 转义按码点生成 UTF-8，原始高位字节按服务器编码校验和转换。非 UTF-8 编码下混合两类字节、SQL_ASCII、未知编码或非法序列均不猜测数据库默认值，而采用安全的 PHP 兜底值。

## 15. 元数据缓存

`MetadataReader` 在进程内缓存字段元数据，也支持导出/导入纯 PHP 数组，供 PHP-FPM 部署时复用并通过 OPcache 降低反射成本。缓存不包含 `ReflectionProperty` 等不可序列化对象。

```php
use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Gateway\PdoConnection;
use Pixiaoka\Orm\Metadata\MetadataReader;

// 构建/部署阶段：为实际使用的模型预热。
$reader = new MetadataReader();
foreach ([User::class, Article::class] as $model) {
    $reader->read($model);
}
$cache = $reader->export();
file_put_contents(
    '/path/to/orm-metadata.php',
    '<?php return ' . var_export($cache, true) . ';',
);

// 请求启动：可将同一个 Reader 注入多个 Gateway。
$metadata = new MetadataReader(require '/path/to/orm-metadata.php');
$gateway = new EntityGateway(new PdoConnection($pdo), $metadata);
```

导出格式为 `['version' => 1, 'models' => [模型类名 => 元数据数组]]`；也可调用 `$reader->import($cache)` 导入已有 Reader。版本、结构或首次读取时的模型定义不一致会抛 `MetadataException`，此时应重新生成缓存，不能手工拼接内部元数据。关系元数据仍按需读取与校验。模型部署和缓存更新必须保持同一版本，缓存不是跨环境自动失效系统。

## 16. 索引声明与 Schema 差异对比

模型类可重复声明 `#[Index]`，属性名或真实列名均可，顺序就是索引列顺序：

```php
use Pixiaoka\Orm\Annotation\Index;

#[Index(['tenant_id', 'email'], name: 'uniq_tenant_email', unique: true)]
#[Index(['created_at'], name: 'idx_article_created_at')]
final class Article extends Entity
{
    // 字段与主键定义
}
```

声明仅参与元数据与 Schema 差异比较，不会在正常查询时自动创建索引。读取数据库实时结构后可生成差异报告：

```php
use Pixiaoka\Orm\Metadata\MetadataReader;
use Pixiaoka\Orm\Schema\SchemaDiffer;
use Pixiaoka\Orm\Schema\SchemaInspector;

$meta = (new MetadataReader())->read(Article::class);
$table = (new SchemaInspector($pdo))->table('article');
$differ = new SchemaDiffer();
$report = $differ->compare($meta, $table, 'mysql');
$statements = $differ->previewSql($meta, $table, 'mysql');
```

支持 `mysql`、`pgsql`、`sqlite`，比较字段新增/删除、语义类型、可空性及二级索引。报告结构：

```php
[
    'table' => 'article',
    'driver' => 'mysql',
    'changes' => [[
        'kind' => 'add_column',
        'name' => 'summary',
        'expected' => 'text',
        'actual' => null,
        'sql' => 'ALTER TABLE ...;',
        'executable' => true,
        'note' => null,
    ]],
    'hasChanges' => true,
    'hasUnsupported' => false,
]
```

自定义 `Castable` 没有通用数据库类型猜测，构造时必须给出完整三方言映射；内置 `Decimal` 实现默认使用 decimal/text 映射，也可按需显式覆盖：

```php
$differ = new SchemaDiffer([
    Money::class => [
        'mysql' => 'bigint',
        'pgsql' => 'bigint',
        'sqlite' => 'integer',
    ],
]);
```

类型对比包括已声明的 `DECIMAL`/`NUMERIC` 精度与小数位数、定长和变长字符列的长度，以及 PostgreSQL 时间戳的精度与时区语义。模型索引无法表达部分索引的谓词，因此遇到 SQLite 或 PostgreSQL 的部分索引时会拒绝比较。

可用 `new SchemaDiffer(columnDefaults: ['users' => ['status' => 'active']])` 按表名和列名声明新增列的数据库默认值。支持与模型字段类型一致的 `int`、`bool` 和不含 NUL 字节的 UTF-8 `string`。PHP 属性初始值不声明数据库默认值。新增必填列缺少受支持的默认值时，需要手工制定数据回填方案。此选项只作用于新增列。

主键变更和收紧 `NOT NULL` 需要手工审核并迁移。SQLite 修改类型或可空性也需要重建表。只要存在标记为不可执行的变更，`previewSql()` 就会抛出异常。删列、索引重建、约束、数据与权限应在应用迁移流程中审核。**Differ 只生成报告和预览 SQL。**

## 17. 可观测性

```php
use Pixiaoka\Orm\Observability\Event;
use Pixiaoka\Orm\Observability\SqlEvent;
use Pixiaoka\Orm\Observability\TransactionEvent;
use Pixiaoka\Orm\Observability\SessionEvent;

$unsubscribe = $gateway->subscribe(function (Event $event): void {
    if ($event instanceof SqlEvent) {
        // SQL、operation、model、durationMs、successful、parameterNames、
        // affectedRows/resultRows、exceptionClass、context。
    }
    if ($event instanceof TransactionEvent) {
        // begin/commit/rollback；受管连接的每层 SAVEPOINT 也可能产生事件。
        // 不应把每个事件都解释为一次独立物理数据库提交。
    }
    if ($event instanceof SessionEvent) {
        // bind/discard/restore；successful 表示清理结果。
    }
});
```

也可传入实现 `EventListener::onEvent(Event $event): void` 的对象。返回的闭包可幂等取消订阅。监听器异常不会改变 SQL 或事务结果，默认不输出日志；同一 Dispatcher 重入时丢弃嵌套事件。无监听器时跳过事件构造和执行计时。

观测回调不得重入同一连接执行 ORM 操作，也不得通过 `Session::use()`、`Session::scope()` 或 `Session::discard()` 换绑或清理当前业务 Session。独立连接的嵌套事件保留外层保护，不会提前放开这些限制。

可以用完全独立的 Gateway/Connection 直接写观测库；独立写入不加入业务事务，也不保证与业务事务原子提交。直接调用 PDO/Connection 不属于 ORM 重入保护范围。`rollback successful=true` 仅表示回滚清理 API 成功，不证明之前失败的 commit 没有生效。

`ContextInfo::$type` 为 root/fiber/coroutine，`$id` 是进程内上下文对象 `spl_object_id()`，不是跨请求或分布式追踪 ID。事件不包含参数值、查询结果、实体、连接、原异常对象、消息或堆栈；SQL 原文仍可能含手写字面量秘密，不能视为完全脱敏。只覆盖经过 Gateway 的 SQL、事务与 Session 操作，应用直接调用 PDO/Connection、SchemaInspector 不在范围内。可选 `Clock` 构造参数用于确定性计时测试。

## 18. 测试与真实数据库验收

```bash
composer install
composer test
composer analyse
```

默认 PHPUnit 测试使用 SQLite，跳过要求显式配置 MySQL 或 PostgreSQL 连接的用例。运行完整矩阵前，请先在 PHP CLI 启用 `pdo_sqlite`、`pdo_mysql` 和 `pdo_pgsql`。

MySQL/PostgreSQL 推荐使用独立 Docker 测试实例。请使用临时数据库，不要指向生产库；以下端口是本机示例，可按实际映射修改：

```bash
docker run --name pixiaoka-orm-mysql-test \
  -e MYSQL_ROOT_PASSWORD=local-only-password -e MYSQL_DATABASE=orm_test \
  -p 127.0.0.1:32768:3306 -d mysql:8.4

docker run --name pixiaoka-orm-pgsql-test \
  -e POSTGRES_PASSWORD=local-only-password -e POSTGRES_DB=orm_test \
  -p 127.0.0.1:32770:5432 -d postgres:16-alpine

# 待容器健康检查通过后执行；以下环境变量优先于 .env
DB_PGSQL_HOST=127.0.0.1 DB_PGSQL_PORT=32770 \
DB_PGSQL_NAME=orm_test DB_PGSQL_USER=postgres DB_PGSQL_PASSWORD=local-only-password \
DB_MYSQL_HOST=127.0.0.1 DB_MYSQL_PORT=32768 \
DB_MYSQL_NAME=orm_test DB_MYSQL_USER=root DB_MYSQL_PASSWORD=local-only-password \
php tests/orm_live_verify.php
```

`DB_MYSQL_HOST/PORT/NAME/USER/PASSWORD`、`DB_PGSQL_HOST/PORT/NAME/USER/PASSWORD` 分别配置两个数据库；两个真实库均不可达时脚本使用 SQLite 兜底。`orm_live_verify.php` 使用随机表名，按 PDO 登记并只清理本次创建的表；SQLite 兜底通过不能算真实 MySQL/PostgreSQL 通过。完成后应停止并删除上述专用容器，不要复用其他业务容器。

### PHPUnit 实连测试

模型生成和其他实连测试读取 `PIXIAOKA_ORM_LIVE_*`。部分事务测试还需要 `ORM_TEST_*`。数据库就绪后，在测试终端设置两组变量：

```bash
export PIXIAOKA_ORM_LIVE_MYSQL_DSN='mysql:host=127.0.0.1;port=32768;dbname=orm_test;charset=utf8mb4'
export PIXIAOKA_ORM_LIVE_MYSQL_USER=root PIXIAOKA_ORM_LIVE_MYSQL_PASSWORD=local-only-password
export PIXIAOKA_ORM_LIVE_PGSQL_DSN='pgsql:host=127.0.0.1;port=32770;dbname=orm_test'
export PIXIAOKA_ORM_LIVE_PGSQL_USER=postgres PIXIAOKA_ORM_LIVE_PGSQL_PASSWORD=local-only-password
export PIXIAOKA_ORM_LIVE_SQLITE_DSN='sqlite::memory:'
export ORM_TEST_MYSQL_DSN="$PIXIAOKA_ORM_LIVE_MYSQL_DSN"
export ORM_TEST_MYSQL_USER="$PIXIAOKA_ORM_LIVE_MYSQL_USER" ORM_TEST_MYSQL_PASSWORD="$PIXIAOKA_ORM_LIVE_MYSQL_PASSWORD"
export ORM_TEST_PGSQL_DSN="$PIXIAOKA_ORM_LIVE_PGSQL_DSN"
export ORM_TEST_PGSQL_USER="$PIXIAOKA_ORM_LIVE_PGSQL_USER" ORM_TEST_PGSQL_PASSWORD="$PIXIAOKA_ORM_LIVE_PGSQL_PASSWORD"
php vendor/bin/phpunit --display-skipped --fail-on-skipped
```

提交 `5cbe063` 已在 SQLite 3.53.4、MySQL 8.4.13 和 PostgreSQL 16.16 上完成本地验证。PHP 8.3.37、8.4.28、8.5.13 各通过 **732 项测试、14,779 条断言，零跳过**。GitHub CI 在 PHP 8.3–8.5 上运行 SQLite 测试，并在 PHP 8.3 上运行 MySQL/PostgreSQL 实连任务。

## 19. 项目集成示例

本节演示如何集成到独立业务项目。示例假设该项目的 `config/database.php` 中存在名为 `pgsql` 的 PostgreSQL 连接；它不是独立核心库附带的配置。一个典型的模型迁移：

```php
// app/model/Product.php —— 旧方式（继承 BaseModel）
// ↓ 改为 Orm Entity ↓

namespace app\model;

use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\CreatedAt;
use Pixiaoka\Orm\Annotation\PrimaryKey;
use Pixiaoka\Orm\Annotation\UpdatedAt;
use Pixiaoka\Orm\Entity;

final class Product extends Entity
{
    #[Column]
    #[PrimaryKey(generated: true)]
    public int $id;

    #[Column]
    public string $name;

    #[Column]
    public int $category_id;

    #[Column]
    public string $price;  // 用 BcDecimal 可改为: public BcDecimal $price;

    #[Column]
    #[CreatedAt]
    public int $created_at;

    #[Column]
    #[UpdatedAt]
    public int $updated_at = 0;

    public static function table(): string
    {
        return 'pc_product';  // 注意 config/database.php 中 prefix 为 'pc_'
    }
}
```

webman 中间件中初始化（伪代码）：

```php
namespace app\middleware;

use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Gateway\PdoConnection;
use Pixiaoka\Orm\Session;
use Webman\MiddlewareInterface;
use Webman\Http\Response;
use Webman\Http\Request;

class OrmMiddleware implements MiddlewareInterface
{
    private \PDO $pdo;

    public function __construct()
    {
        // webman 常驻进程，构造一次即可
        $config = config('database')['pgsql'];
        $dsn = "pgsql:host={$config['host']};port={$config['port']};dbname={$config['db']}";
        $this->pdo = new \PDO($dsn, $config['username'], $config['password']);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function process(Request $request, callable $handler): Response
    {
        Session::use(new EntityGateway(
            connection: new PdoConnection($this->pdo),
        ));

        try {
            return $handler($request);
        } finally {
            Session::discard();
        }
    }
}
```

控制器中使用：

```php
namespace app\controller;

use app\model\Product;
use Webman\Http\Response;

class ProductController
{
    public function detail(int $id): Response
    {
        $product = Product::find(['id' => $id]);
        if (!$product) {
            return json(['code' => 404, 'msg' => '商品不存在']);
        }
        return json(['code' => 0, 'data' => $product->toArray()]);
    }

    public function list(): Response
    {
        $products = Product::query()
            ->where('category_id', 1)
            ->orderBy('created_at', 'DESC')
            ->limit(20)
            ->get();

        return json(['code' => 0, 'data' => array_map(fn($p) => $p->toArray(), $products)]);
    }
}
```