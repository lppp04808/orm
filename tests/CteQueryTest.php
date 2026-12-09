<?php

declare(strict_types=1);

namespace Tests\Pixiaoka\Orm;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pixiaoka\Orm\Annotation\Column;
use Pixiaoka\Orm\Annotation\PrimaryKey;
use Pixiaoka\Orm\Annotation\SoftDelete;
use Pixiaoka\Orm\Entity;
use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Gateway\PdoConnection;
use Pixiaoka\Orm\Query\Builder;
use Pixiaoka\Orm\Query\JoinClause;
use Pixiaoka\Orm\Session;

#[Group('db-integration')]
final class CteQueryTest extends TestCase
{
    #[DataProvider('drivers')]
    public function testCteCompositionCountPreviewAndSnapshot(string $driver): void
    {
        $pdo = $this->connect($driver);
        $connection = new PdoConnection($pdo);
        $table = 'cte_orders_' . bin2hex(random_bytes(5));
        $quoted = $connection->quoteIdentifier($table);
        $pdo->exec("CREATE TABLE $quoted (id INTEGER PRIMARY KEY, user_id INTEGER, amount INTEGER NOT NULL, deleted_at VARCHAR(32) NULL)");
        CteOrder::$testTable = $table;

        try {
            $pdo->exec("INSERT INTO $quoted VALUES (1, 10, 20, NULL), (2, 10, 30, NULL), (3, 20, 40, NULL), (4, 30, 15, NULL), (5, 10, 90, '2026-01-01')");
            Session::scope(new EntityGateway($connection), function () use ($connection): void {
                $totals = CteOrder::query()->select('user_id')->aggregate('SUM', 'amount', 'amount')
                    ->whereRaw('amount > :min', ['min' => 10])->groupBy('user_id');
                $large = CteOrder::query()->fromCte('totals')->select('user_id', 'amount')->whereOp('amount', '>', 20);
                $query = CteOrder::query()->withCte('Totals', $totals)->withCte('large_totals', $large)
                    ->fromCte('large_totals')->alias('a')->select('a.user_id', 'a.amount')
                    ->join('totals', 'b', static fn (JoinClause $join) => $join->on('a.user_id', '=', 'b.user_id'))
                    ->whereRaw('a.amount > :min', ['min' => 25])->orderBy('a.amount', 'DESC')->limit(1)->offset(1);

                $built = $query->build();
                self::assertSame(['q0' => 10, 'q1' => 20, 'q2' => 25], $built['params']);
                self::assertStringStartsWith('WITH ' . $connection->quoteIdentifier('Totals') . ' AS (', $built['sql']);
                self::assertSame(1, substr_count($built['sql'], $connection->quoteIdentifier('Totals') . ' AS ('));
                $totals->where('id', 999);
                $large->where('user_id', 999);
                self::assertSame($built, $query->build());
                self::assertSame(2, $query->count());
                $count = $query->countSql();
                self::assertSame($built['params'], $count['params']);
                self::assertStringStartsWith('WITH ', $count['sql']);
                self::assertStringNotContainsString(' LIMIT ', $count['sql']);
                self::assertStringNotContainsString(' OFFSET ', $count['sql']);
                self::assertStringNotContainsString(' ORDER BY ', $count['sql']);
                self::assertStringContainsString('a.amount > 25', $query->preview()->rows());
                self::assertStringContainsString('SELECT COUNT(*)', $query->preview()->count());
                $row = $query->row();
                self::assertSame(20, (int) $row['user_id']);
                self::assertSame(40, (int) $row['amount']);
                self::assertSame(40, (int) $query->value('amount'));
                self::assertCount(1, $query->rows());
                self::assertSame($built, $query->build());

                $inputs = CteOrder::query()->select('id')->where('id', 1);
                $base = CteOrder::query()->withCte('chosen', $inputs)
                    ->whereIn('id', CteOrder::query()->fromCte('chosen')->select('id'));
                self::assertSame(1, $base->count('id'));
                self::assertSame(1, $base->first()?->id);
                $union = CteOrder::query()->select('id')->where('id', 2)->unionAll(
                    CteOrder::query()->withCte('chosen', $inputs)->fromCte('chosen')->select('id'),
                )->orderBy('id');
                self::assertSame([1, 2], array_map('intval', array_column($union->rows(), 'id')));
                self::assertSame(2, $union->count());

                $usingSharedCte = CteOrder::query()->withCte('all_ids', CteOrder::query()->select('id')->orderBy('id')->limit(4))
                    ->fromCte('all_ids')->select('id')->where('id', 1)
                    ->unionAll(CteOrder::query()->fromCte('all_ids')->select('id')->where('id', 2))
                    ->orderBy('id')->limit(1);
                self::assertSame([1], array_map('intval', array_column($usingSharedCte->rows(), 'id')));
                self::assertSame(2, $usingSharedCte->count());
                self::assertStringContainsString(' LIMIT 4)', $usingSharedCte->countSql()['sql']);

                $preview = $query->preview();
                $snapshotSql = $preview->rows();
                $query->where('a.user_id', 999);
                self::assertSame($snapshotSql, $preview->rows());
                self::assertSame([], $query->rows());
            });
        } finally {
            CteOrder::$testTable = 'cte_orders';
            $pdo->exec("DROP TABLE $quoted");
        }
    }

    public function testCteSourceUsesOutputNamesAndValuesInsteadOfModelMetadata(): void
    {
        $pdo = $this->connect('sqlite');
        $pdo->exec('CREATE TABLE cte_orders (id INTEGER PRIMARY KEY, user_id INTEGER, deleted_at VARCHAR(32))');
        $pdo->exec('INSERT INTO cte_orders (id, user_id) VALUES (1, 10)');
        Session::scope(new EntityGateway(new PdoConnection($pdo)), function (): void {
            $body = CteOrder::query()->selectAs('user_id', 'userId')->selectRaw("'paid' AS id");
            $query = CteOrder::query()->withCte('result', $body)->fromCte('result')->where('id', 'paid')->where('userId', 10);
            self::assertSame(['userId' => 10, 'id' => 'paid'], $query->row());
            self::assertSame(1, $query->count('id'));
            self::assertStringNotContainsString('deleted_at', substr($query->build()['sql'], strpos($query->build()['sql'], ') SELECT') + 2));
        });
    }

    public function testRejectsUnsupportedOrOutOfScopeCteBeforeExecutingSql(): void
    {
        $gateway = new EntityGateway(new PdoConnection($this->connect('sqlite')));
        $otherGateway = new EntityGateway(new PdoConnection($this->connect('sqlite')));
        Session::scope($gateway, function () use ($otherGateway): void {
            $body = CteOrder::query()->select('id');
            $query = CteOrder::query()->withCte('picked', $body)->fromCte('picked')->where('id', 1);
            $subquery = CteOrder::query()->whereIn('id', (clone $query)->select('id'));
            $nested = CteOrder::query()->withCte('inner_rows', $body)->fromCte('inner_rows')->select('id');
            $cases = [
                'valid identifier' => [fn () => CteOrder::query()->withCte('schema.picked', $body)],
                'Duplicate CTE name' => [fn () => $query->withCte('PICKED', $body)],
                'same EntityGateway' => [fn () => $query->withCte('foreign_rows', new Builder(CteOrder::class, $otherGateway))],
                'same Builder' => [fn () => $query->withCte('self_rows', $query)],
                'not visible' => [
                    fn () => CteOrder::query()->fromCte('missing')->build(),
                    fn () => CteOrder::query()->withCte('self_rows', CteOrder::query()->fromCte('self_rows'))->build(),
                    fn () => CteOrder::query()->withCte('first_rows', CteOrder::query()->fromCte('later_rows'))
                        ->withCte('later_rows', $body)->build(),
                    fn () => CteOrder::query()->withCte('outer_rows', $nested)->fromCte('inner_rows')->build(),
                ],
                'shadows a model table' => [fn () => CteOrder::query()->withCte(CteOrder::table(), $body)->build()],
                'hydrate entities' => [fn () => $query->get(), fn () => $query->preview()->first()],
                'UPDATE/DELETE' => [
                    fn () => $query->delete(), fn () => $query->restore(), fn () => $query->preview()->update(['amount' => 5]),
                    fn () => $subquery->forceDelete(), fn () => $subquery->preview()->increment('amount'),
                ],
                'row lock' => [
                    fn () => CteOrder::query()->withCte('locked', (clone $body)->forUpdate()),
                    fn () => (clone $query)->forUpdate()->count(),
                ],
                'eager loading' => [fn () => CteOrder::query()->withCte('eager_rows', (clone $body)->with('orders'))],
                'inside the base-table CTE' => [fn () => (clone $query)->withTrashed()->preview()->rows()],
                'orGroup()' => [fn () => CteOrder::query()->orGroup(fn (Builder $group) => $group->withCte('picked', $body))],
            ];
            foreach ($cases as $message => $casesForMessage) {
                foreach ($casesForMessage as $case) {
                    try {
                        $case();
                        self::fail('Expected validation error: ' . $message);
                    } catch (InvalidArgumentException $e) {
                        self::assertStringContainsString($message, $e->getMessage());
                    }
                }
            }
        });
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    private function connect(string $driver): PDO
    {
        if ($driver === 'sqlite') {
            return new PDO('sqlite::memory:');
        }
        $prefix = 'PIXIAOKA_ORM_LIVE_' . strtoupper($driver);
        $dsn = getenv($prefix . '_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped($prefix . '_DSN is not configured');
        }

        return new PDO($dsn, getenv($prefix . '_USER') ?: null, getenv($prefix . '_PASSWORD') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}

final class CteOrder extends Entity
{
    public static string $testTable = 'cte_orders';

    #[Column, PrimaryKey]
    public int $id;

    #[Column('user_id')]
    public int $userId;

    #[Column]
    public int $amount;

    #[Column('deleted_at'), SoftDelete]
    public ?\DateTimeImmutable $deletedAt = null;

    public static function table(): string
    {
        return self::$testTable;
    }
}
