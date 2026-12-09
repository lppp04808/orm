<?php

declare(strict_types=1);

namespace Tests\Pixiaoka\Orm;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\BelongsTo;
use Pixiaoka\Orm\Annotation\HasMany;
use Pixiaoka\Orm\Annotation\PrimaryKey;
use Pixiaoka\Orm\Annotation\SoftDelete;
use Pixiaoka\Orm\Annotation\Version;
use Pixiaoka\Orm\Entity;
use Pixiaoka\Orm\Gateway\Connection;
use Pixiaoka\Orm\Gateway\DriverAwareConnection;
use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Gateway\ManagedConnection;
use Pixiaoka\Orm\Gateway\PdoConnection;
use Pixiaoka\Orm\Exception\OptimisticLockException;
use Pixiaoka\Orm\Query\JoinClause;
use Pixiaoka\Orm\Session;

#[Group('db-integration')]
final class SqlDialectLiveQueryTest extends TestCase
{
    private PDO $pdo;
    private SqlDialectRecordingConnection $connection;
    private string $ordersTable;
    private string $tagsTable;

    protected function setUp(): void
    {
        Session::discard();
    }

    protected function tearDown(): void
    {
        Session::discard();
        LiveSqlOrder::$tableName = 'live_sql_orders';
        LiveSqlTag::$tableName = 'live_sql_tags';
    }

    #[DataProvider('liveDrivers')]
    public function testQueryCompositionAndConditionalWritesAgainstRealDatabase(string $driver): void
    {
        $this->pdo = $this->connect($driver);
        $this->connection = new SqlDialectRecordingConnection(new PdoConnection($this->pdo));
        $this->ordersTable = 'orm_live_sql_orders_' . bin2hex(random_bytes(5));
        $this->tagsTable = 'orm_live_sql_tags_' . bin2hex(random_bytes(5));
        LiveSqlOrder::$tableName = $this->ordersTable;
        LiveSqlTag::$tableName = $this->tagsTable;

        $orders = $this->connection->quoteIdentifier($this->ordersTable);
        $tags = $this->connection->quoteIdentifier($this->tagsTable);
        try {
            $this->pdo->exec("CREATE TABLE $orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, sku VARCHAR(32) NOT NULL, qty INTEGER NOT NULL)");
            $this->pdo->exec("CREATE TABLE $tags (order_id INTEGER NOT NULL, label VARCHAR(32) NOT NULL, PRIMARY KEY (order_id, label))");
            $this->pdo->exec("INSERT INTO $orders VALUES (1, 1, 'A', 2), (2, 1, 'B', 3), (3, 2, 'C', 4), (4, 2, 'D', 8)");
            $this->pdo->exec("INSERT INTO $tags VALUES (1, 'paid'), (2, 'new'), (3, 'paid')");
            Session::use(new EntityGateway($this->connection));

            $visibleTags = LiveSqlTag::query()->select('order_id')->whereOp('label', '!=', 'void');
            $joined = LiveSqlOrder::query()->alias('o')
                ->selectAs('o.sku', 'sku')
                ->selectAs('t.label', 'label')
                ->leftJoin($this->tagsTable, 't', static fn (JoinClause $join) => $join
                    ->on('o.id', '=', 't.order_id')
                    ->where('t.label', '=', 'paid'))
                ->whereIn('o.id', $visibleTags)
                ->where('o.user_id', 1)
                ->orderBy('o.id');
            $built = $joined->build();
            self::assertSame(['q0' => 'paid', 'q1' => 'void', 'q2' => 1], $built['params'], $driver);
            self::assertStringContainsString('LEFT JOIN', $built['sql'], $driver);
            self::assertStringContainsString(' IN (SELECT ', $built['sql'], $driver);
            self::assertSame([
                ['sku' => 'A', 'label' => 'paid'],
                ['sku' => 'B', 'label' => null],
            ], $joined->rows(), $driver);
            self::assertSame($built['sql'], $this->connection->lastQuery()['sql'], $driver);
            self::assertSame($built['params'], $this->connection->lastQuery()['params'], $driver);

            $grouped = LiveSqlOrder::query()->select('user_id')
                ->aggregate('SUM', 'qty', 'total_qty')
                ->whereOp('qty', '>=', 2)
                ->groupBy('user_id')
                ->having('SUM(qty)', '>', 5)
                ->orderBy('user_id');
            $groupedSql = $grouped->build();
            self::assertSame(['q0' => 2, 'q1' => 5], $groupedSql['params'], $driver);
            self::assertStringContainsString(' GROUP BY ', $groupedSql['sql'], $driver);
            self::assertStringContainsString(' HAVING SUM(', $groupedSql['sql'], $driver);
            self::assertSame([['user_id' => 2, 'total_qty' => '12']], array_map(
                static fn (array $row): array => ['user_id' => (int) $row['user_id'], 'total_qty' => (string) $row['total_qty']],
                $grouped->rows(),
            ), $driver);
            self::assertSame($groupedSql['sql'], $this->connection->lastQuery()['sql'], $driver);

            $first = LiveSqlOrder::query()->selectAs('sku', 'sku')->where('user_id', 1);
            $second = LiveSqlOrder::query()->selectAs('sku', 'sku')->where('user_id', 2);
            $union = $first->unionAll($second)->orderBy('sku')->limit(3)->offset(1);
            $unionSql = $union->build();
            self::assertSame(['q0' => 1, 'q1' => 2], $unionSql['params'], $driver);
            self::assertStringContainsString('UNION ALL', $unionSql['sql'], $driver);
            self::assertSame([['sku' => 'B'], ['sku' => 'C'], ['sku' => 'D']], $union->rows(), $driver);
            self::assertSame($unionSql['sql'], $this->connection->lastQuery()['sql'], $driver);

            $update = LiveSqlOrder::query()->where('sku', 'B')->update(['qty' => 9]);
            self::assertSame(1, $update, $driver);
            $lastWrite = $this->connection->lastWrite();
            self::assertStringStartsWith('UPDATE ', $lastWrite['sql'], $driver);
            self::assertSame(['q0' => 9, 'q1' => 'B'], $lastWrite['params'], $driver);
            self::assertSame(9, (int) $this->pdo->query("SELECT qty FROM $orders WHERE sku = 'B'")->fetchColumn(), $driver);

            LiveSqlOrder::upsert(['id' => 2, 'user_id' => 1, 'sku' => 'B', 'qty' => 11], ['qty']);
            $upsert = $this->connection->lastWrite();
            self::assertStringContainsString($driver === 'mysql' ? 'ON DUPLICATE KEY UPDATE' : 'ON CONFLICT', $upsert['sql'], $driver);
            self::assertSame(11, (int) $this->pdo->query("SELECT qty FROM $orders WHERE id = 2")->fetchColumn(), $driver);

            self::assertSame(1, LiveSqlOrder::query()->where('sku', 'D')->delete(), $driver);
            self::assertStringStartsWith('DELETE FROM ', $this->connection->lastWrite()['sql'], $driver);
            self::assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM $orders")->fetchColumn(), $driver);

            $this->assertBatchSoftDeleteRelationsAndSavepoints($driver);
            $this->assertSoftDeleteLifecycle($driver);
            $this->assertQueryEdgesDeltaAndLocks($driver);
            $this->assertConstraintFailureRecovery($driver);
            $this->assertOptimisticLockAcrossConnections($driver);
            Session::use(new EntityGateway($this->connection));
            $this->assertBulkBoundariesAndAtomicFailure($driver);
        } finally {
            Session::discard();
            $this->pdo->exec("DROP TABLE IF EXISTS $tags");
            $this->pdo->exec("DROP TABLE IF EXISTS $orders");
        }
    }

    private function assertBatchSoftDeleteRelationsAndSavepoints(string $driver): void
    {
        $suffix = bin2hex(random_bytes(5));
        $parentsTable = 'orm_live_sql_parents_' . $suffix;
        $childrenTable = 'orm_live_sql_children_' . $suffix;
        $parents = $this->connection->quoteIdentifier($parentsTable);
        $children = $this->connection->quoteIdentifier($childrenTable);
        LiveSqlParent::$tableName = $parentsTable;
        LiveSqlChild::$tableName = $childrenTable;

        try {
            $this->pdo->exec("CREATE TABLE $parents (id INTEGER PRIMARY KEY, name VARCHAR(32) NOT NULL, deleted_at TIMESTAMP NULL)");
            $this->pdo->exec("CREATE TABLE $children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, name VARCHAR(32) NOT NULL, deleted_at TIMESTAMP NULL)");
            Session::discard();
            Session::use($this->gatewayForLiveConnection());

            LiveSqlParent::insertAll([
                ['id' => 1, 'name' => 'parent-a', 'deleted_at' => null],
                ['id' => 2, 'name' => 'parent-b', 'deleted_at' => null],
            ]);
            self::assertSame(['parent-a', 'parent-b'], $this->pdo
                ->query("SELECT name FROM $parents ORDER BY id")
                ->fetchAll(PDO::FETCH_COLUMN), $driver);

            LiveSqlChild::insertAll([
                ['id' => 11, 'parent_id' => 1, 'name' => 'active-child', 'deleted_at' => null],
                ['id' => 12, 'parent_id' => 1, 'name' => 'deleted-child', 'deleted_at' => null],
                ['id' => 21, 'parent_id' => 2, 'name' => 'other-child', 'deleted_at' => null],
            ]);
            $insertStatements = array_values(array_filter(
                $this->connection->statements,
                static fn (array $statement): bool => $statement['kind'] === 'write'
                    && str_starts_with(ltrim($statement['sql']), 'INSERT'),
            ));
            self::assertNotEmpty($insertStatements, $driver);
            $lastInsert = $insertStatements[array_key_last($insertStatements)];
            self::assertStringContainsString('INSERT INTO', $lastInsert['sql'], $driver);
            self::assertNotEmpty($lastInsert['params'], $driver);

            $childQuery = LiveSqlParent::query()->whereHas('children')->orderBy('id');
            $childSql = $childQuery->build();
            self::assertStringContainsString('EXISTS', $childSql['sql'], $driver);
            self::assertSame([], $childSql['params'], $driver);
            self::assertSame([['id' => 1], ['id' => 2]], $childQuery->select('id')->rows(), $driver);

            self::assertSame(1, LiveSqlChild::query()->where('id', 12)->delete(), $driver);
            $activeChildren = LiveSqlParent::query()->where('id', 1)->with('children')->first()?->loadedRelation('children');
            self::assertCount(1, $activeChildren, $driver);
            self::assertSame('active-child', $activeChildren[0]->name, $driver);
            self::assertSame(0, LiveSqlParent::query()->where('id', 1)->whereHas('children', static fn ($query) => $query
                ->where('name', 'deleted-child'))
                ->count(), $driver);

            LiveSqlParent::transaction(function () use ($driver, $parents): void {
                LiveSqlParent::query()->where('id', 1)->update(['name' => 'outer-before']);
                try {
                    LiveSqlParent::transaction(static function (): void {
                        LiveSqlParent::query()->where('id', 1)->update(['name' => 'inner-rolled-back']);
                        throw new \RuntimeException('rollback savepoint');
                    });
                } catch (\RuntimeException $e) {
                    self::assertSame('rollback savepoint', $e->getMessage(), $driver);
                }
                self::assertSame('outer-before', $this->pdo->query("SELECT name FROM $parents WHERE id = 1")->fetchColumn(), $driver);
                LiveSqlParent::query()->where('id', 2)->update(['name' => 'outer-committed']);
            });
            self::assertSame('outer-before', $this->pdo->query("SELECT name FROM $parents WHERE id = 1")->fetchColumn(), $driver);
            self::assertSame('outer-committed', $this->pdo->query("SELECT name FROM $parents WHERE id = 2")->fetchColumn(), $driver);
            self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM $parents WHERE name = 'inner-rolled-back'")->fetchColumn(), 'rolled-back inner write must not persist');
        } finally {
            Session::discard();
            $this->pdo->exec("DROP TABLE IF EXISTS $children");
            $this->pdo->exec("DROP TABLE IF EXISTS $parents");
            LiveSqlParent::$tableName = 'live_sql_parents';
            LiveSqlChild::$tableName = 'live_sql_children';
            Session::use(new EntityGateway($this->connection));
        }
    }

    private function assertBulkBoundariesAndAtomicFailure(string $driver): void
    {
        $this->connection->statements = [];
        $baseCount = (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->ordersTable}")->fetchColumn();
        $rows = [];
        for ($index = 0; $index < 501; $index++) {
            $rows[] = ['id' => 1000 + $index, 'user_id' => 9, 'sku' => 'BULK-' . $index, 'qty' => $index];
        }
        LiveSqlOrder::insertAll($rows);
        self::assertSame(501, (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->ordersTable} WHERE user_id = 9")->fetchColumn(), $driver);
        $bulkWrites = array_values(array_filter(
            $this->connection->statements,
            static fn (array $statement): bool => $statement['kind'] === 'write' && str_starts_with(ltrim($statement['sql']), 'INSERT'),
        ));
        self::assertCount(2, $bulkWrites, $driver);
        self::assertSame(1000, (int) $this->pdo->query("SELECT id FROM {$this->ordersTable} WHERE sku = 'BULK-0'")->fetchColumn(), $driver);
        self::assertSame(1500, (int) $this->pdo->query("SELECT id FROM {$this->ordersTable} WHERE sku = 'BULK-500'")->fetchColumn(), $driver);
        LiveSqlOrder::insertAll([]);
        self::assertSame(501, (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->ordersTable} WHERE user_id = 9")->fetchColumn(), 'empty batch must be a no-op');

        $failureRows = [];
        for ($index = 0; $index < 500; $index++) {
            $failureRows[] = ['id' => 3000 + $index, 'user_id' => 10, 'sku' => 'ATOMIC-' . $index, 'qty' => $index];
        }
        $failureRows[] = ['id' => 1, 'user_id' => 10, 'sku' => 'ATOMIC-DUPLICATE', 'qty' => 2];
        try {
            LiveSqlOrder::insertAll($failureRows);
            self::fail($driver . ': duplicate primary key must fail the batch');
        } catch (\PDOException) {
        }
        self::assertSame($baseCount + 501, (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->ordersTable}")->fetchColumn(), $driver);
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->ordersTable} WHERE id = 2000")->fetchColumn(), $driver);
        try {
            $this->pdo->query("SELECT COUNT(*) FROM {$this->ordersTable}")->fetchColumn();
            self::assertTrue(true, 'connection remains usable after rollback');
        } catch (\Throwable $e) {
            self::fail($driver . ': connection unusable after batch rollback: ' . $e->getMessage());
        }
    }

    private function assertOptimisticLockAcrossConnections(string $driver): void
    {
        if ($driver === 'sqlite') {
            return;
        }
        $suffix = bin2hex(random_bytes(5));
        $tableName = 'orm_live_sql_versions_' . $suffix;
        $table = $this->connection->quoteIdentifier($tableName);
        LiveSqlVersion::$tableName = $tableName;
        $secondPdo = $this->connect($driver);
        $secondConnection = new SqlDialectRecordingConnection(new PdoConnection($secondPdo));
        try {
            $this->pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, name VARCHAR(32) NOT NULL, revision INTEGER NOT NULL)");
            $this->pdo->exec("INSERT INTO $table VALUES (1, 'initial', 1)");
            $leftGateway = new EntityGateway($this->connection);
            $rightGateway = new EntityGateway($secondConnection);
            Session::discard();
            Session::use($leftGateway);
            $left = LiveSqlVersion::find(['id' => 1]);
            self::assertNotNull($left, $driver);
            Session::discard();
            Session::use($rightGateway);
            $right = LiveSqlVersion::find(['id' => 1]);
            self::assertNotNull($right, $driver);

            Session::discard();
            Session::use($leftGateway);
            $left->name = 'winner';
            $left->save();
            self::assertSame(2, $left->revision, $driver);
            Session::discard();
            Session::use($rightGateway);
            $right->name = 'stale';
            try {
                $right->save();
                self::fail($driver . ': stale version update must fail');
            } catch (OptimisticLockException $e) {
                self::assertSame('UPDATE', $e->operation, $driver);
            }
            self::assertSame('winner', $this->pdo->query("SELECT name FROM $table WHERE id = 1")->fetchColumn(), $driver);
            self::assertSame(2, (int) $this->pdo->query("SELECT revision FROM $table WHERE id = 1")->fetchColumn(), $driver);
            $right->refresh();
            self::assertSame('winner', $right->name, $driver);
            self::assertSame(2, $right->revision, $driver);
            Session::discard();
            Session::use(new EntityGateway($this->connection));
        } finally {
            Session::discard();
            if ($driver === 'sqlite') {
                $secondPdo->exec("DROP TABLE IF EXISTS $table");
            } else {
                $this->pdo->exec("DROP TABLE IF EXISTS $table");
            }
            LiveSqlVersion::$tableName = 'live_sql_versions';
        }
    }

    private function assertSoftDeleteLifecycle(string $driver): void
    {
        $tableName = 'orm_live_sql_soft_delete_' . bin2hex(random_bytes(5));
        $table = $this->connection->quoteIdentifier($tableName);
        LiveSqlChild::$tableName = $tableName;
        Session::discard();
        Session::use(new EntityGateway($this->connection));
        try {
            $this->pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, name VARCHAR(32) NOT NULL, deleted_at TIMESTAMP NULL)");
            $this->pdo->exec("INSERT INTO $table VALUES (21, 2, 'soft-delete-lifecycle', NULL)");
            $row = LiveSqlChild::query()->where('id', 21)->first();
            self::assertNotNull($row, $driver);
            $row->delete();
            self::assertNull(LiveSqlChild::find(['id' => 21]), $driver);
            self::assertSame(1, LiveSqlChild::query()->withTrashed()->where('id', 21)->count(), $driver);
            self::assertSame(1, LiveSqlChild::query()->onlyTrashed()->where('id', 21)->count(), $driver);
            $trashed = LiveSqlChild::query()->onlyTrashed()->where('id', 21)->first();
            self::assertNotNull($trashed, $driver);
            $trashed->restore();
            self::assertNotNull(LiveSqlChild::find(['id' => 21]), $driver);
            self::assertSame(1, LiveSqlChild::query()->where('id', 21)->delete(), $driver);
            self::assertSame(1, LiveSqlChild::query()->onlyTrashed()->where('id', 21)->forceDelete(), $driver);
            self::assertSame(0, LiveSqlChild::query()->withTrashed()->where('id', 21)->count(), $driver);
        } finally {
            Session::discard();
            $this->pdo->exec("DROP TABLE IF EXISTS $table");
            LiveSqlChild::$tableName = 'live_sql_children';
            Session::use(new EntityGateway($this->connection));
        }
    }

    private function assertQueryEdgesDeltaAndLocks(string $driver): void
    {
        self::assertSame([], LiveSqlOrder::query()->whereIn('id', [])->rows(), $driver);
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], LiveSqlOrder::query()->whereNotIn('id', [])->select('id')->orderBy('id')->rows(), $driver);
        $between = LiveSqlOrder::query()->whereOp('id', 'BETWEEN', [2, 3])->select('id')->orderBy('id');
        self::assertSame(['q0' => 2, 'q1' => 3], $between->build()['params'], $driver);
        self::assertSame([['id' => 2], ['id' => 3]], $between->rows(), $driver);
        $nested = LiveSqlOrder::query()->where('user_id', 1)->orGroup(static fn ($q) => $q->where('sku', 'A')->where('sku', 'B'));
        self::assertSame(['q0' => 1, 'q1' => 'A', 'q2' => 'B'], $nested->build()['params'], $driver);
        $nestedRows = $nested->select('id')->orderBy('id')->rows();
        self::assertSame([1, 2], array_map(static fn (array $row): int => (int) $row['id'], $nestedRows), $driver);

        $exists = LiveSqlOrder::query()->whereIn('id', LiveSqlTag::query()->select('order_id')->where('label', 'paid'))->select('id')->orderBy('id');
        self::assertSame(['q0' => 'paid'], $exists->build()['params'], $driver);
        self::assertSame([['id' => 1], ['id' => 3]], $exists->rows(), $driver);
        $derived = LiveSqlOrder::query()->select('user_id')->aggregate('SUM', 'qty', 'total')->groupBy('user_id');
        $outer = LiveSqlOrder::query()->from($derived, 'totals')->select('user_id', 'total')->whereOp('total', '>', 3)->orderBy('user_id');
        self::assertSame([['user_id' => 1, 'total' => '13'], ['user_id' => 2, 'total' => '4']], array_map(
            static fn (array $row): array => ['user_id' => (int) $row['user_id'], 'total' => (string) $row['total']],
            $outer->rows(),
        ), $driver);

        self::assertSame(1, LiveSqlOrder::query()->where('id', 1)->increment('qty', 2, ['sku' => 'A-DELTA']), $driver);
        self::assertSame(4, (int) $this->pdo->query("SELECT qty FROM {$this->ordersTable} WHERE id = 1")->fetchColumn(), $driver);
        self::assertSame(1, LiveSqlOrder::query()->where('id', 1)->decrement('qty', 1, ['sku' => 'A-DELTA-2']), $driver);
        self::assertSame(3, (int) $this->pdo->query("SELECT qty FROM {$this->ordersTable} WHERE id = 1")->fetchColumn(), $driver);
        self::assertSame(0, LiveSqlOrder::query()->where('id', 99999)->increment('qty'), $driver . ': increment with no matched row');
        self::assertSame(3, (int) $this->pdo->query("SELECT qty FROM {$this->ordersTable} WHERE id = 1")->fetchColumn(), $driver);

        $lockSql = LiveSqlOrder::query()->where('id', 1)->limit(1)->forUpdate()->build();
        $shareSql = LiveSqlOrder::query()->where('id', 1)->forShare()->build();
        if ($driver === 'sqlite') {
            self::assertStringContainsString('FOR UPDATE', $lockSql['sql'], $driver);
            self::assertStringContainsString('FOR SHARE', $shareSql['sql'], $driver);
            return;
        }
        self::assertStringContainsString('FOR UPDATE', $lockSql['sql'], $driver);
        self::assertStringEndsWith('FOR SHARE', $shareSql['sql'], $driver);
        Session::discard();
        Session::use(new EntityGateway($this->connection));
        $secondPdo = $this->connect($driver);
        if ($driver === 'mysql') {
            $secondPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        } else {
            $secondPdo->exec("SET lock_timeout = '1s'");
        }
        $this->pdo->beginTransaction();
        try {
            self::assertSame([['id' => 1]], LiveSqlOrder::query()->where('id', 1)->select('id')->forUpdate()->rows(), $driver);
            $secondPdo->beginTransaction();
            try {
                $secondPdo->exec("UPDATE {$this->ordersTable} SET qty = qty + 1 WHERE id = 1");
                self::fail($driver . ': competing connection must wait on FOR UPDATE lock');
            } catch (\PDOException $e) {
                $driverErrorCode = $e->errorInfo[1] ?? null;
                self::assertSame(
                    $driver === 'mysql' ? 1205 : '55P03',
                    $driver === 'mysql' ? $driverErrorCode : $e->getCode(),
                    $driver . ': lock timeout must be the reason the competing write failed',
                );
            } finally {
                if ($secondPdo->inTransaction()) {
                    $secondPdo->rollBack();
                }
            }
            self::assertSame(3, (int) $this->pdo->query("SELECT qty FROM {$this->ordersTable} WHERE id = 1")->fetchColumn(), $driver);
            $this->pdo->commit();
            $secondPdo->beginTransaction();
            self::assertSame(1, $secondPdo->exec("UPDATE {$this->ordersTable} SET qty = qty + 1 WHERE id = 1"), $driver . ': competing write succeeds after lock release');
            $secondPdo->commit();
            self::assertSame(4, (int) $this->pdo->query("SELECT qty FROM {$this->ordersTable} WHERE id = 1")->fetchColumn(), $driver);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($secondPdo->inTransaction()) {
                $secondPdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertConstraintFailureRecovery(string $driver): void
    {
        $table = $this->connection->quoteIdentifier($this->ordersTable);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("UPDATE $table SET sku = 'must-rollback' WHERE id = 1");
            $this->pdo->exec("INSERT INTO $table (id, user_id, sku, qty) VALUES (1, 99, 'constraint-duplicate', 1)");
            self::fail($driver . ': duplicate primary key must fail');
        } catch (\PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
        self::assertSame('A-DELTA-2', $this->pdo->query("SELECT sku FROM $table WHERE id = 1")->fetchColumn(), $driver);
        self::assertSame(1, (int) $this->pdo->query('SELECT 1')->fetchColumn(), $driver);
        Session::discard();
        Session::use(new EntityGateway($this->connection));
    }

    private function gatewayForLiveConnection(): EntityGateway
    {
        return new EntityGateway($this->connection);
    }

    /** @return array<string, array{string}> */
    public static function liveDrivers(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    private function connect(string $driver): PDO
    {
        if ($driver === 'sqlite') {
            if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                self::markTestSkipped('PDO driver sqlite is not installed');
            }

            return new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        $prefix = 'PIXIAOKA_ORM_LIVE_' . strtoupper($driver);
        $dsn = getenv($prefix . '_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped($prefix . '_DSN is not configured');
        }
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO driver ' . $driver . ' is not installed');
        }
        $user = getenv($prefix . '_USER');
        $password = getenv($prefix . '_PASSWORD');

        return new PDO($dsn, $user === false ? null : $user, $password === false ? null : $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}

final class LiveSqlOrder extends Entity
{
    public static string $tableName = 'live_sql_orders';

    #[Column, PrimaryKey]
    public int $id;

    #[Column]
    public int $user_id;

    #[Column]
    public string $sku;

    #[Column]
    public int $qty;

    public static function table(): string
    {
        return self::$tableName;
    }
}

final class LiveSqlTag extends Entity
{
    public static string $tableName = 'live_sql_tags';

    #[Column, PrimaryKey(order: 1)]
    public int $order_id;

    #[Column, PrimaryKey(order: 2)]
    public string $label;

    public static function table(): string
    {
        return self::$tableName;
    }
}

final class LiveSqlVersion extends Entity
{
    public static string $tableName = 'live_sql_versions';

    #[Column, PrimaryKey]
    public int $id;

    #[Column]
    public string $name;

    #[Column, Version]
    public int $revision;

    public static function table(): string
    {
        return self::$tableName;
    }
}

final class LiveSqlParent extends Entity
{
    public static string $tableName = 'live_sql_parents';

    #[Column, PrimaryKey]
    public int $id;

    #[Column]
    public string $name;

    #[Column, SoftDelete]
    public ?\DateTimeImmutable $deleted_at = null;

    public static function table(): string
    {
        return self::$tableName;
    }

    #[HasMany(target: LiveSqlChild::class, localKey: ['id'], foreignKey: ['parent_id'])]
    public function children(): \Pixiaoka\Orm\Relation\HasMany
    {
        return $this->makeRelation();
    }
}

final class LiveSqlChild extends Entity
{
    public static string $tableName = 'live_sql_children';

    #[Column, PrimaryKey]
    public int $id;

    #[Column]
    public int $parent_id;

    #[Column]
    public string $name;

    #[Column, SoftDelete]
    public ?\DateTimeImmutable $deleted_at = null;

    public static function table(): string
    {
        return self::$tableName;
    }

    #[BelongsTo(target: LiveSqlParent::class, localKey: ['parent_id'], foreignKey: ['id'])]
    public function parent(): \Pixiaoka\Orm\Relation\BelongsTo
    {
        return $this->makeRelation();
    }
}

final class SqlDialectRecordingConnection implements Connection, DriverAwareConnection, ManagedConnection
{
    /** @var list<array{sql: string, params: array<string, mixed>, kind: string}> */
    public array $statements = [];

    public function __construct(private readonly PdoConnection $inner)
    {
    }

    /** @return array{sql: string, params: array<string, mixed>} */
    public function lastQuery(): array
    {
        foreach (array_reverse($this->statements) as $statement) {
            if ($statement['kind'] === 'query') {
                return ['sql' => $statement['sql'], 'params' => $statement['params']];
            }
        }
        throw new \LogicException('No query has been recorded');
    }

    /** @return array{sql: string, params: array<string, mixed>} */
    public function lastWrite(): array
    {
        foreach (array_reverse($this->statements) as $statement) {
            if ($statement['kind'] === 'write') {
                return ['sql' => $statement['sql'], 'params' => $statement['params']];
            }
        }
        throw new \LogicException('No write has been recorded');
    }

    public function execute(string $sql, array $params): int
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params, 'kind' => 'write'];
        return $this->inner->execute($sql, $params);
    }

    public function queryOne(string $sql, array $params): ?array
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params, 'kind' => 'query'];
        return $this->inner->queryOne($sql, $params);
    }

    public function queryAll(string $sql, array $params): array
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params, 'kind' => 'query'];
        return $this->inner->queryAll($sql, $params);
    }

    public function lastInsertId(): string
    {
        return $this->inner->lastInsertId();
    }

    public function quoteIdentifier(string $identifier): string
    {
        return $this->inner->quoteIdentifier($identifier);
    }

    public function supportsReturning(): bool
    {
        return $this->inner->supportsReturning();
    }

    public function driver(): string
    {
        return $this->inner->driver();
    }

    public function beginTransaction(): bool
    {
        return $this->inner->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->inner->commit();
    }

    public function rollback(): bool
    {
        return $this->inner->rollback();
    }

    public function ping(): bool
    {
        return $this->inner->ping();
    }

    public function forceRollback(): bool
    {
        return $this->inner->forceRollback();
    }
}
