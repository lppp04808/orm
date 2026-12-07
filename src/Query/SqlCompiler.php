<?php

declare(strict_types=1);

namespace Pixiaoka\Orm\Query;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use Pixiaoka\Orm\Cast\Decimal;
use Pixiaoka\Orm\Exception\RelationException;
use Pixiaoka\Orm\Gateway\EntityGateway;
use Pixiaoka\Orm\Metadata\FieldMeta;
use Pixiaoka\Orm\Relation\Subquery;

/** @internal 结构化 SELECT/UNION/UPDATE/DELETE 的纯编译器；不持有 Builder。 */
final readonly class SqlCompiler
{
    public function __construct(
        private EntityGateway    $gateway,
        private RelationCompiler $relations,
    ) {
    }

    /** 仅供 SQL 调试预览使用；输出不得作为参数化执行的替代。 @param array<string, int|float|string|bool|null> $params */
    public static function interpolate(string $sql, array $params, string $driver): string
    {
        $out = \Pixiaoka\Orm\Sql\SqlLexer::replacePlaceholders($sql, $driver, static function (string $name) use ($params, $driver): string {
            if (!array_key_exists($name, $params)) {
                throw new InvalidArgumentException('SQL preview is missing parameter: ' . $name);
            }

            return self::literal($params[$name], $driver);
        });

        return $out;
    }

    private static function literal(int|float|string|bool|null $value, string $driver): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $driver === 'pgsql' ? ($value ? 'TRUE' : 'FALSE') : ($value ? '1' : '0');
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                throw new InvalidArgumentException('SQL preview requires finite floating-point parameters');
            }
            $literal = sprintf('%.14H', $value);
            if ((float) $literal !== $value) {
                $literal = sprintf('%.17H', $value);
            }

            // 保留浮点类型，避免把 1.0 悄悄变成整数字面量。
            return preg_match('/^[+-]?\d+$/', $literal) === 1 ? $literal . '.0' : $literal;
        }

        $escaped = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $ord = ord($value[$i]);
            $escaped .= match (true) {
                $ord === 0 => '\\0',
                $ord === 9 => '\\t',
                $ord === 10 => '\\n',
                $ord === 13 => '\\r',
                $ord < 32 || $ord === 127 => sprintf('\\x%02X', $ord),
                $value[$i] === "'" => "''",
                $value[$i] === '\\' && $driver === 'mysql' => '\\\\',
                default => $value[$i],
            };
        }

        return "'" . $escaped . "'";
    }

    /** @return array{sql: string, params: array<string, int|float|string|bool|null>} */
    public function buildSelect(string $class, QueryState $state): array
    {
        $this->assertDeferredRelationExecution($state);
        $this->relations->assertRelationParentSupported($class, $state);
        $ctx = new RenderContext();
        $sql = $this->renderSelect($class, $state, $ctx);

        return ['sql' => $sql, 'params' => $ctx->params()];
    }

    /** @return array{sql: string, params: array<string, int|float|string|bool|null>} */
    public function buildCount(string $class, QueryState $state, string $column = '*'): array
    {
        $this->assertDeferredRelationExecution($state);
        $this->relations->assertRelationParentSupported($class, $state);
        $this->relations->assertNoRelationCounts($state, 'countSql()');
        $ctx = new RenderContext();
        $this->assertCteSelect($state, $ctx);
        if ($this->isSimpleBaseQuery($state)) {
            $sql = $this->renderWithCtes($state, $ctx, function () use ($class, $state, $ctx, $column): string {
                $from = $this->renderFrom($class, $state, $ctx);
                $where = $this->renderWhereClause($class, $state, $ctx);
                $expression = $column === '*' ? '*' : $this->quote($column);

                return 'SELECT COUNT(' . $expression . ') FROM ' . $from . $where;
            });

            return ['sql' => $sql, 'params' => $ctx->params()];
        }

        if ($column !== '*') {
            $column = $this->complexCountColumn($state, $column);
        }

        // 复杂查询：包裹去 ORDER/LIMIT/OFFSET/lock 的完整 SELECT。
        $clone = clone $state;
        $clone->orderBy = [];
        $clone->limit = null;
        $clone->offset = 0;
        $clone->lockMode = null;
        $sql = $this->renderWithCtes($clone, $ctx, function () use ($class, $clone, $ctx, $column): string {
            $inner = $this->renderSelectBody($class, $clone, $ctx);
            $expression = $column === '*' ? '*' : $this->quote($column);

            return 'SELECT COUNT(' . $expression . ') FROM (' . $inner . ') AS ' . $this->quote('orm_count');
        });

        return ['sql' => $sql, 'params' => $ctx->params()];
    }

    /** COUNT(column) 只允许结果集语义明确、可直接定位的输出别名；不能用 COUNT(*) 冒充。 */
    private function complexCountColumn(QueryState $state, string $column): string
    {
        $unsupported = static fn (): \LogicException => new \LogicException(
            'This complex query does not support COUNT(' . $column . '); use count() for result rows or an explicit aggregate() for column semantics',
        );
        if ($state->groupBy !== [] || $state->having !== [] || $state->joins !== []
            || $state->unions !== [] || $state->derivedFrom !== null || $state->projection === []) {
            throw $unsupported();
        }
        if (count($state->projection) !== 1) {
            throw $unsupported();
        }
        $projection = $state->projection[0];
        if ($projection['kind'] === 'raw') {
            throw $unsupported();
        }
        $name = match ($projection['kind']) {
            'as', 'aggregate' => $projection['alias'],
            default => ($parts = explode('.', $projection['column']))[count($parts) - 1],
        };
        if (!is_string($name) || strcasecmp($name, $column) !== 0) {
            throw $unsupported();
        }

        return $name;
    }

    /** @return array{sql: string, params: array<string, int|float|string|bool|null>} */
    public function buildUpdate(string $class, QueryState $state, array $set): array
    {
        $this->assertDeferredRelationExecution($state);
        $this->relations->assertRelationParentSupported($class, $state);
        $this->assertWritable($state);
        if ($set === []) {
            throw new InvalidArgumentException('UPDATE SET cannot be empty');
        }
        if (!$this->hasUserCondition($state)) {
            throw new InvalidArgumentException('UPDATE requires a WHERE condition; full-table updates are rejected');
        }

        $meta = $this->gateway->meta($class);
        $ctx = new RenderContext(allowCtes: false);
        $sets = [];
        foreach ($set as $column => $value) {
            $field = $this->resolveUpdateField($class, $column);
            if (isset($sets[$field->column])) {
                throw new InvalidArgumentException('Duplicate UPDATE column: ' . $field->column);
            }
            $casted = $this->castValue($class, $field->column, $value);
            $sets[$field->column] = $this->quote($field->column) . ' = ' . $ctx->bind($casted);
        }
        $where = $this->renderWhereClause($class, $state, $ctx);
        if ($where === '') {
            throw new InvalidArgumentException('UPDATE WHERE cannot be empty; full-table updates are rejected');
        }
        $sql = 'UPDATE ' . $this->quote($meta->table) . ' SET ' . implode(', ', $sets) . $where;

        return ['sql' => $sql, 'params' => $ctx->params()];
    }

    /** @return array{sql: string, params: array<string, int|float|string|bool|null>} */
    public function buildDeltaUpdate(
        string $class,
        QueryState $state,
        string $column,
        string $operator,
        int|float $amount,
        array $extra = [],
    ): array {
        $this->assertDeferredRelationExecution($state);
        $this->relations->assertRelationParentSupported($class, $state);
        $this->assertWritable($state);
        if (!$this->hasUserCondition($state)) {
            throw new InvalidArgumentException('UPDATE requires a WHERE condition; full-table updates are rejected');
        }
        if (!in_array($operator, ['+', '-'], true)) {
            throw new InvalidArgumentException('Delta UPDATE operator must be + or -');
        }
        if (is_nan($amount) || is_infinite($amount) || $amount <= 0.0) {
            throw new InvalidArgumentException('Delta UPDATE amount must be a finite number greater than zero');
        }
        $field = $this->resolveUpdateField($class, $column);
        $type = $field->typeName();
        if (!in_array($type, ['int', 'float'], true)) {
            throw new InvalidArgumentException('Delta UPDATE column must have an int or float type: ' . $field->column);
        }
        if ($type === 'int' && is_float($amount)) {
            throw new InvalidArgumentException('Delta UPDATE on an int column requires an int amount: ' . $field->column);
        }

        $meta = $this->gateway->meta($class);
        $ctx = new RenderContext(allowCtes: false);
        $quotedColumn = $this->quote($field->column);
        $sets = [$field->column => $quotedColumn . ' = ' . $quotedColumn . ' ' . $operator . ' ' . $ctx->bind($amount)];
        foreach ($extra as $extraColumn => $value) {
            if (!is_string($extraColumn)) {
                throw new InvalidArgumentException('Delta UPDATE extra field names must be strings');
            }
            $extraField = $this->resolveUpdateField($class, $extraColumn);
            if ($extraField->column === $field->column) {
                throw new InvalidArgumentException('Delta UPDATE extra fields cannot include the target column: ' . $field->column);
            }
            if (isset($sets[$extraField->column])) {
                throw new InvalidArgumentException('Duplicate UPDATE column: ' . $extraField->column);
            }
            $sets[$extraField->column] = $this->quote($extraField->column) . ' = '
                . $ctx->bind($this->castValue($class, $extraField->column, $value));
        }
        $where = $this->renderWhereClause($class, $state, $ctx);
        if ($where === '') {
            throw new InvalidArgumentException('UPDATE WHERE cannot be empty; full-table updates are rejected');
        }
        $sql = 'UPDATE ' . $this->quote($meta->table) . ' SET ' . implode(', ', $sets) . $where;

        return ['sql' => $sql, 'params' => $ctx->params()];
    }

    /** @return array{sql: string, params: array<string, int|float|string|bool|null>} */
    public function buildDelete(string $class, QueryState $state): array
    {
        $this->assertDeferredRelationExecution($state);
        $this->relations->assertRelationParentSupported($class, $state);
        $this->assertWritable($state);
        if (!$this->hasUserCondition($state)) {
            throw new InvalidArgumentException('DELETE requires a WHERE condition; full-table deletes are rejected');
        }
        $meta = $this->gateway->meta($class);
        $ctx = new RenderContext(allowCtes: false);
        $where = $this->renderWhereClause($class, $state, $ctx);
        if ($where === '') {
            throw new InvalidArgumentException('DELETE WHERE cannot be empty; full-table deletes are rejected');
        }
        $sql = 'DELETE FROM ' . $this->quote($meta->table) . $where;

        return ['sql' => $sql, 'params' => $ctx->params()];
    }

    public function renderSelect(string $class, QueryState $state, RenderContext $ctx): string
    {
        $this->assertCteSelect($state, $ctx);

        return $this->renderWithCtes($state, $ctx, fn (): string => $this->renderSelectBody($class, $state, $ctx));
    }

    /** @param callable(): string $renderBody */
    private function renderWithCtes(QueryState $state, RenderContext $ctx, callable $renderBody): string
    {
        if ($state->ctes === []) {
            return $renderBody();
        }
        $names = array_keys($state->ctes);
        $ctx->beginCteScope($names);
        try {
            $definitions = [];
            foreach ($state->ctes as $definition) {
                $query = $definition['builder'];
                $name = $definition['name'];
                $definitions[] = $this->quote($name) . ' AS ('
                    . $this->renderSelect($query->modelClass(), $query->state, $ctx) . ')';
                $ctx->declareCte($name);
            }

            return 'WITH ' . implode(', ', $definitions) . ' ' . $renderBody();
        } finally {
            $ctx->endCteScope($names);
        }
    }

    private function assertCteSelect(QueryState $state, RenderContext $ctx): void
    {
        if ($state->ctes === [] && $state->cteFrom === null) {
            return;
        }
        if (!$ctx->allowCtes) {
            $this->assertNoCtes($state, 'UPDATE/DELETE');
        }
        if ($state->lockMode !== null) {
            throw new InvalidArgumentException('CTE queries do not support row locks');
        }
        if ($state->cteFrom !== null) {
            $this->assertNoEagerRelations($state, 'CTE sources');
            if ($state->softDeleteMode !== 'default') {
                throw new InvalidArgumentException('Apply withTrashed()/onlyTrashed() inside the base-table CTE definition');
            }
        }
    }

    private function renderSelectBody(string $class, QueryState $state, RenderContext $ctx): string
    {
        if ($state->unions !== []) {
            if ($state->lockMode !== null) {
                throw new InvalidArgumentException('UNION queries do not support row locks');
            }
            $union = $this->renderUnionSql($class, $state, $ctx);
            // MySQL 的派生表不能可靠保留末尾复合查询 ORDER BY 的作用域。
            $sql = $this->gateway->driver() === 'mysql'
                ? 'SELECT * FROM (' . $union . ') AS ' . $this->quote('orm_union_result')
                : $union;
            if ($state->orderBy !== [] && $this->gateway->driver() !== 'mysql') {
                $sql = 'SELECT * FROM (' . $union . ') AS ' . $this->quote('orm_union_result');
            }
            if ($state->nestedUnion) {
                // 分支自身的排序分页先在自己的派生表内消费，整体再成为外层 UNION 分支。
                $sql .= $this->renderOrderBy($ctx, $state->orderBy)
                    . $this->renderLimitOffset($state->limit, $state->offset);

                return 'SELECT * FROM (' . $sql . ') AS ' . $this->quote('orm_union_branch');
            }
        } else {
            $sql = $this->renderSelectCore($class, $state, $ctx);
        }

        if ($state->orderBy !== []) {
            $sql .= $this->renderOrderBy($ctx, $state->orderBy);
        }

        $lock = $state->lockMode === null ? '' : ($state->lockMode === 'UPDATE' ? ' FOR UPDATE' : ' FOR SHARE');
        // PostgreSQL 的锁子句在 LIMIT/OFFSET 前；MySQL 在分页后。SQLite 执行前会明确拒绝。
        if ($lock !== '' && $this->gateway->driver() === 'pgsql') {
            $sql .= $lock . $this->renderLimitOffset($state->limit, $state->offset);
        } else {
            $sql .= $this->renderLimitOffset($state->limit, $state->offset) . $lock;
        }

        return $sql;
    }

    public function renderSelectCore(string $class, QueryState $state, RenderContext $ctx): string
    {
        $sql = 'SELECT ';
        if ($state->distinct) {
            $sql .= 'DISTINCT ';
        }
        $sql .= $this->renderProjection($class, $state, $ctx) . ' FROM ' . $this->renderFrom($class, $state, $ctx);
        $sql .= $this->renderJoins($state, $ctx);
        $sql .= $this->renderWhereClause($class, $state, $ctx);

        if ($state->groupBy !== []) {
            $cols = array_map(fn (string $c): string => $this->quote($c), $state->groupBy);
            $sql .= ' GROUP BY ' . implode(', ', $cols);
        }

        if ($state->having !== []) {
            $parts = [];
            foreach ($state->having as $having) {
                if ($having['kind'] === 'raw') {
                    $parts[] = $ctx->mergeRaw($having['sql'], $having['params'] ?? [], $this->connectionDriver());
                } else {
                    $expr = $this->renderHavingExpression($having['expression']);
                    $parts[] = $expr . ' ' . $having['operator'] . ' ' . $ctx->bind($this->assertScalar($having['value']));
                }
            }
            $sql .= ' HAVING ' . implode(' AND ', $parts);
        }

        return $sql;
    }

    public function renderUnionSql(string $class, QueryState $state, RenderContext $ctx): string
    {
        if ($state->lockMode !== null) {
            throw new InvalidArgumentException('UNION queries do not support row locks');
        }
        $sql = $this->renderUnionBranch(
            $class,
            $state,
            $ctx,
            $state->unionFirstOrderBy ?? [],
            $state->unionFirstLimit,
            $state->unionFirstOffset,
        );
        foreach ($state->unions as $union) {
            $other = $union['builder'];
            $this->assertNoLock($other, 'UNION subquery');
            $this->assertUnionCompatibility($class, $state, $other);
            $sql .= ($union['all'] ? ' UNION ALL ' : ' UNION ')
                . $this->renderUnion($other->modelClass(), $other->state, $ctx);
        }

        return $sql;
    }

    public function renderUnion(string $class, QueryState $state, RenderContext $ctx): string
    {
        $branch = clone $state;
        $this->assertCteSelect($branch, $ctx);
        if ($branch->ctes !== []) {
            // 单个 UNION 分支的 WITH 要留在该分支的派生表内。
            return 'SELECT * FROM (' . $this->renderSelect($class, $branch, $ctx) . ') AS ' . $this->quote('orm_union_branch');
        }
        $branch->nestedUnion = true;
        if ($branch->unions !== []) {
            return $this->renderSelect($class, $branch, $ctx);
        }

        return $this->renderUnionBranch($class, $branch, $ctx, $branch->orderBy, $branch->limit, $branch->offset);
    }

    public function renderUnionBranch(
        string $class,
        QueryState $state,
        RenderContext $ctx,
        array $orderBy,
        ?int $limit,
        int $offset,
    ): string {
        $sql = $this->renderSelectCore($class, $state, $ctx);
        if ($orderBy !== [] || $limit !== null || $offset > 0) {
            $sql .= $this->renderOrderBy($ctx, $orderBy) . $this->renderLimitOffset($limit, $offset);
            // 各分支排序分页都先成为派生表；MySQL 尤其不能把排序留在复合分支外。
            $sql = 'SELECT * FROM (' . $sql . ') AS ' . $this->quote('orm_union');
        }

        return $sql;
    }

    public function renderProjection(string $class, QueryState $state, RenderContext $ctx): string
    {
        $this->relations->assertRelationParentSupported($class, $state);
        $this->assertProjectionAliasesUnique($class, $state);
        $parts = [];
        if ($state->projection === [] && $state->cteFrom !== null) {
            $parts[] = $this->quote($state->tableAlias ?? $this->cteSourceName($state->cteFrom, $ctx)) . '.*';
        } elseif ($state->projection === []) {
            $meta = $this->gateway->meta($class);
            $qualifier = null;
            if ($state->joins !== []) {
                $qualifier = $state->tableAlias;
                if ($qualifier === null) {
                    $segments = explode('.', $meta->table);
                    $qualifier = end($segments);
                }
            } elseif ($state->relationAlias !== null) {
                $qualifier = $state->relationAlias;
            }
            $columns = array_map(
                fn ($f) => $this->quote($qualifier === null ? $f->column : $qualifier . '.' . $f->column),
                array_values($meta->fields),
            );
            $parts = $columns;
        } else {
            foreach ($state->projection as $proj) {
                switch ($proj['kind']) {
                    case 'column':
                        $parts[] = $this->quote($proj['column']);
                        break;
                    case 'as':
                        $parts[] = $this->quote($proj['column']) . ' AS ' . $this->quote($proj['alias']);
                        break;
                    case 'raw':
                        $parts[] = $ctx->mergeRaw($proj['sql'], $proj['params'] ?? [], $this->connectionDriver());
                        break;
                    case 'aggregate':
                        $inner = $proj['column'] === '*' ? '*' : $this->quote($this->relations->relationColumn($class, $state, $proj['column']));
                        $agg = $proj['function'] . '(' . ($proj['distinct'] ? 'DISTINCT ' : '') . $inner . ')';
                        $parts[] = $agg . ($proj['alias'] !== null ? ' AS ' . $this->quote($proj['alias']) : '');
                        break;
                }
            }
        }
        foreach ($state->relationCounts as $count) {
            $subquery = $this->relations->relationQuery($class, $state, $count['relation'], $ctx, true);
            $parts[] = '(' . $this->renderSelect($subquery->modelClass(), $subquery->state, $ctx) . ') AS ' . $this->quote($count['alias']);
        }

        return implode(', ', $parts);
    }

    public function renderFrom(string $class, QueryState $state, RenderContext $ctx): string
    {
        if ($state->derivedFrom !== null) {
            $subquery = $state->derivedFrom['builder'];
            $sub = $this->renderSelect($subquery->modelClass(), $subquery->state, $ctx);

            return '(' . $sub . ') AS ' . $this->quote($state->derivedFrom['alias']);
        }

        if ($state->cteFrom !== null) {
            $from = $this->quote($this->cteSourceName($state->cteFrom, $ctx));
        } else {
            $table = $this->baseTable($class);
            if ($ctx->hasCte($table)) {
                throw new InvalidArgumentException('CTE shadows a model table: ' . $table . '; use a different CTE name or explicit fromCte()');
            }
            $from = $this->quote($table);
        }
        $alias = $state->tableAlias ?? $state->relationAlias;
        if ($alias !== null) {
            $from .= ' AS ' . $this->quote($alias);
        }

        return $from;
    }

    private function cteSourceName(string $name, RenderContext $ctx): string
    {
        return $ctx->visibleCte($name)
            ?? throw new InvalidArgumentException('CTE is not visible in this query: ' . $name);
    }

    public function renderJoins(QueryState $state, RenderContext $ctx): string
    {
        if ($state->joins === []) {
            return '';
        }
        $sql = '';
        foreach ($state->joins as $join) {
            if ($join['type'] === 'RAW') {
                $sql .= ' ' . $ctx->mergeRaw($join['raw'], $join['params'] ?? [], $this->connectionDriver());
                continue;
            }
            $table = $join['table'];
            if ($ctx->hasCte($table)) {
                $table = $this->cteSourceName($table, $ctx);
            }
            $sql .= ' ' . $join['type'] . ' JOIN ' . $this->quote($table) . ' AS ' . $this->quote($join['alias']);
            /** @var JoinClause $clause */
            $clause = $join['on'];
            if ($clause->isEmpty()) {
                throw new InvalidArgumentException($join['type'] . ' JOIN requires an ON condition; explicitly use joinRaw() when no ON condition is needed');
            }
            $parts = [];
            foreach ($clause->conditions() as $cond) {
                if ($cond['kind'] === 'on') {
                    $parts[] = [
                        'boolean' => $cond['boolean'],
                        'sql' => $this->quote($cond['left']) . ' ' . $cond['operator'] . ' ' . $this->quote($cond['right']),
                    ];
                } else {
                    $parts[] = [
                        'boolean' => $cond['boolean'],
                        'sql' => $this->quote($cond['left']) . ' ' . $cond['operator'] . ' ' . $ctx->bind($this->assertScalar($cond['right'])),
                    ];
                }
            }
            $sql .= ' ON ' . $this->joinBoolean($parts);
        }

        return $sql;
    }

    /** @param list<array{boolean: string, sql: string}> $parts */
    public function joinBoolean(array $parts): string
    {
        $sql = '';
        foreach ($parts as $i => $part) {
            $sql .= ($i === 0 ? '' : ' ' . $part['boolean'] . ' ') . $part['sql'];
        }

        return $sql;
    }

    public function renderWhereClause(string $class, QueryState $state, RenderContext $ctx): string
    {
        $clauses = [];
        if ($state->cteFrom === null && $state->softDeleteMode !== 'with') {
            $field = $this->gateway->meta($class)->softDeleteField();
            if ($field !== null) {
                $column = $this->quote($this->relations->relationColumn($class, $state, $field->property));
                $clauses[] = $column . ($state->softDeleteMode === 'only' ? ' IS NOT NULL' : ' IS NULL');
            }
        }
        foreach ($state->where as $condition) {
            $rendered = $this->renderCondition($class, $state, $condition, $ctx);
            if ($rendered !== null) {
                $clauses[] = $rendered;
            }
        }

        foreach ($state->orGroups as $group) {
            $rendered = $this->renderOrGroup($class, $state, $group, $ctx);
            if ($rendered !== null) {
                $clauses[] = $rendered;
            }
        }

        return $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);
    }

    public function renderCondition(
        string $class,
        QueryState $state,
        array $condition,
        RenderContext $ctx,
    ): ?string {
        $column = $condition['column'];
        $operator = $condition['operator'];
        $value = $condition['value'];

        switch ($operator) {
            case 'RAW':
                /** @var Expression $expr */
                $expr = $value;

                return $ctx->mergeRaw($expr->sql, $expr->params, $this->connectionDriver());

            case 'CORRELATION':
                // 仅由 RelationCompiler 用已校验的字段元数据和内部别名构造。
                return (string) $value;

            case 'EXISTS':
            case 'NOT EXISTS':
                $sub = $value instanceof Subquery
                    ? $this->relations->relationQuery($class, $state, $value, $ctx, false)
                    : $value;
                if (!$sub instanceof Builder) {
                    throw new \LogicException('EXISTS conditions require a Builder or relation subquery');
                }
                $this->assertNoLock($sub, 'EXISTS subquery');
                $inner = $this->renderSelect($sub->modelClass(), $sub->state, $ctx);

                return $operator . ' (' . $inner . ')';

            case 'IS NULL':
                return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' IS NULL';

            case 'IS NOT NULL':
                return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' IS NOT NULL';

            case 'IN':
            case 'NOT IN':
                return $this->renderIn($class, $state, $column, $operator, $value, $ctx);

            case 'BETWEEN':
                $lo = $this->castQueryValue($class, $state, $column, $value[0]);
                $hi = $this->castQueryValue($class, $state, $column, $value[1]);

                return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' BETWEEN ' . $ctx->bind($lo) . ' AND ' . $ctx->bind($hi);
        }

        // 标量子查询。
        if ($value instanceof Builder) {
            $this->assertSameGateway($value, 'scalar subquery');
            $this->assertSingleColumn($value, 'scalar subquery');
            $this->assertNoLock($value, 'scalar subquery');
            $inner = $this->renderSelect($value->modelClass(), $value->state, $ctx);

            return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' ' . $operator . ' (' . $inner . ')';
        }

        $casted = $this->castQueryValue($class, $state, $column, $value);

        return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' ' . $operator . ' ' . $ctx->bind($casted);
    }

    public function renderIn(
        string $class,
        QueryState $state,
        string $column,
        string $operator,
        mixed $value,
        RenderContext $ctx,
    ): string {
        if ($value === []) {
            return $operator === 'IN' ? '1 = 0' : '1 = 1';
        }
        if ($value instanceof Builder) {
            $this->assertSameGateway($value, 'IN subquery');
            $this->assertSingleColumn($value, 'IN subquery');
            $this->assertNoLock($value, 'IN subquery');
            $inner = $this->renderSelect($value->modelClass(), $value->state, $ctx);

            return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' ' . $operator . ' (' . $inner . ')';
        }
        $placeholders = [];
        foreach ($value as $v) {
            $placeholders[] = $ctx->bind($this->castQueryValue($class, $state, $column, $v));
        }

        return $this->quote($this->relations->relationColumn($class, $state, $column)) . ' ' . $operator . ' (' . implode(', ', $placeholders) . ')';
    }

    public function renderOrGroup(
        string $class,
        QueryState $state,
        array $group,
        RenderContext $ctx,
    ): ?string {
        $orParts = [];
        foreach ($group['conditions'] as $condition) {
            $rendered = $this->renderCondition($class, $state, $condition, $ctx);
            if ($rendered !== null) {
                $orParts[] = $rendered;
            }
        }
        foreach ($group['groups'] as $subGroup) {
            $rendered = $this->renderOrGroup($class, $state, $subGroup, $ctx);
            if ($rendered !== null) {
                $orParts[] = $rendered;
            }
        }

        return $orParts === [] ? null : '(' . implode(' OR ', $orParts) . ')';
    }

    public function renderOrderBy(RenderContext $ctx, array $orderBy): string
    {
        if ($orderBy === []) {
            return '';
        }
        $parts = [];
        foreach ($orderBy as $order) {
            $parts[] = $order['kind'] === 'raw'
                ? $ctx->mergeRaw($order['sql'], $order['params'] ?? [], $this->connectionDriver())
                : $this->quote($order['column']) . ' ' . $order['direction'];
        }

        return ' ORDER BY ' . implode(', ', $parts);
    }

    public function renderLimitOffset(?int $limit = null, int $offset = 0): string
    {
        if ($limit === null && $offset === 0) {
            return '';
        }
        if ($limit === null) {
            // 只有 OFFSET 时 MySQL 仍需要 LIMIT；普通 LIMIT 不要求连接提供方言能力。
            return match ($this->gateway->driver()) {
                'sqlite' => ' LIMIT -1 OFFSET ' . $offset,
                'mysql' => ' LIMIT 18446744073709551615 OFFSET ' . $offset,
                'pgsql' => ' OFFSET ' . $offset,
                default => throw new \LogicException('Unsupported database dialect'),
            };
        }
        $sql = ' LIMIT ' . $limit;
        if ($offset > 0) {
            $sql .= ' OFFSET ' . $offset;
        }

        return $sql;
    }

    public function assertHavingExpression(string $expression): void
    {
        $trimmed = trim($expression);
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', $trimmed) === 1) {
            return;
        }
        if (preg_match('/^(COUNT|SUM|AVG|MIN|MAX)\(\s*(DISTINCT\s+)?(\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*)\s*\)$/i', $trimmed) === 1) {
            return;
        }
        throw new InvalidArgumentException('HAVING expressions only allow identifiers or controlled aggregate expressions: ' . $expression);
    }

    public function renderHavingExpression(string $expression): string
    {
        $trimmed = trim($expression);
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', $trimmed) === 1) {
            return $this->quote($trimmed);
        }
        preg_match('/^(COUNT|SUM|AVG|MIN|MAX)\(\s*(DISTINCT\s+)?(\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*)\s*\)$/i', $trimmed, $m);
        $function = strtoupper($m[1]);
        $distinct = isset($m[2]) && trim($m[2]) !== '' ? 'DISTINCT ' : '';
        $inner = $m[3] === '*' ? '*' : $this->quote($m[3]);

        return $function . '(' . $distinct . $inner . ')';
    }

    /** @return list<string> */
    public function projectionShape(string $class, QueryState $state): array
    {
        if ($state->projection === []) {
            if ($state->cteFrom !== null) {
                throw new InvalidArgumentException('UNION branches reading a CTE must explicitly select their output columns');
            }
            $shape = array_map(
                static fn ($field): string => strtolower($field->column),
                array_values($this->gateway->meta($class)->fields),
            );
        } else {
            $shape = [];
        }
        foreach ($state->projection as $projection) {
            if ($projection['kind'] === 'raw' || ($projection['kind'] === 'aggregate' && $projection['alias'] === null)) {
                throw new InvalidArgumentException(
                    'UNION branches must use select()/selectAs() or aliased aggregate(); use queryRaw() for complex raw UNION queries',
                );
            }
            $name = match ($projection['kind']) {
                'as', 'aggregate' => $projection['alias'],
                default => ($parts = explode('.', $projection['column']))[count($parts) - 1],
            };
            $shape[] = strtolower($name);
        }
        foreach ($state->relationCounts as $count) {
            $shape[] = strtolower($count['alias']);
        }
        if (count($shape) !== count(array_unique($shape))) {
            throw new InvalidArgumentException('UNION branches cannot contain duplicate output column names or aliases');
        }

        return $shape;
    }

    public function assertProjectionAliasesUnique(string $class, QueryState $state): void
    {
        $names = [];
        if ($state->relationCounts === []) {
            foreach ($state->projection as $projection) {
                if (!in_array($projection['kind'], ['as', 'aggregate'], true) || $projection['alias'] === null) {
                    continue;
                }
                $name = strtolower($projection['alias']);
                if (isset($names[$name])) {
                    throw new InvalidArgumentException('Duplicate SELECT output alias: ' . $projection['alias']);
                }
                $names[$name] = true;
            }

            return;
        }
        if ($state->projection === []) {
            foreach ($this->gateway->meta($class)->fields as $field) {
                $names[strtolower($field->column)] = true;
            }
        }
        foreach ($state->projection as $projection) {
            if ($projection['kind'] === 'raw' || ($projection['kind'] === 'aggregate' && $projection['alias'] === null)) {
                throw new RelationException('withCount() cannot be combined with selectRaw()/aggregate() without explicit output aliases');
            }
            $name = match ($projection['kind']) {
                'as', 'aggregate' => strtolower($projection['alias']),
                default => strtolower(($parts = explode('.', $projection['column']))[count($parts) - 1]),
            };
            if (isset($names[$name])) {
                throw new InvalidArgumentException('Duplicate SELECT output alias: ' . $name);
            }
            $names[$name] = true;
        }
        foreach ($state->relationCounts as $count) {
            $name = strtolower($count['alias']);
            if (isset($names[$name])) {
                throw new InvalidArgumentException('Duplicate SELECT output alias: ' . $count['alias']);
            }
            $names[$name] = true;
        }
    }

    public function assertUnionCompatibility(string $class, QueryState $state, Builder $other): void
    {
        $this->assertSameGateway($other, 'UNION branch');
        $left = $this->firstSelect($class, $state);
        $right = $this->firstSelect($other->modelClass(), $other->state);
        if ($this->projectionShape($left[0], $left[1]) !== $this->projectionShape($right[0], $right[1])) {
            throw new InvalidArgumentException('Every UNION branch must return the same number of columns with identical output names and aliases');
        }
    }

    public function assertNoLock(Builder $builder, string $context): void
    {
        $state = $builder->state;
        if ($state->lockMode !== null) {
            throw new InvalidArgumentException($context . ' must not include a row lock');
        }
        if ($state->derivedFrom !== null) {
            $this->assertNoLock($state->derivedFrom['builder'], $context);
        }
        foreach ($state->unions as $union) {
            $this->assertNoLock($union['builder'], $context);
        }
        foreach ($state->where as $condition) {
            if ($condition['value'] instanceof Builder) {
                $this->assertNoLock($condition['value'], $context);
            }
        }
        foreach ($state->orGroups as $group) {
            $this->assertGroupNoLock($group, $context);
        }
    }

    public function assertGroupNoLock(array $group, string $context): void
    {
        foreach ($group['conditions'] as $condition) {
            if ($condition['value'] instanceof Builder) {
                $this->assertNoLock($condition['value'], $context);
            }
        }
        foreach ($group['groups'] as $nested) {
            $this->assertGroupNoLock($nested, $context);
        }
    }

    public function assertSingleColumn(Builder $builder, string $context): void
    {
        $state = $builder->state;
        if ($state->projection === []) {
            throw new InvalidArgumentException($context . ' must explicitly select() one column');
        }
        $columns = count($state->relationCounts);
        foreach ($state->projection as $projection) {
            if ($projection['kind'] === 'raw') {
                throw new InvalidArgumentException($context . ' using selectRaw() must return one column, or explicitly select() a single column');
            }
            $columns++;
        }
        if ($columns !== 1) {
            throw new InvalidArgumentException($context . ' must return exactly one column');
        }
    }

    public function assertHydratable(QueryState $state): void
    {
        if ($state->cteFrom !== null) {
            throw new InvalidArgumentException('CTE sources cannot hydrate entities; use rows()/row()/value()');
        }
        if (!$this->isSimpleBaseQuery($state)) {
            throw new InvalidArgumentException(
                'This query contains projections/JOIN/GROUP/UNION/derived tables and cannot hydrate entities; use rows()/row()/value()'
            );
        }
    }

    public function assertNoCtes(QueryState $state, string $operation): void
    {
        if ($state->ctes !== [] || $state->cteFrom !== null) {
            throw new InvalidArgumentException($operation . ' does not support CTEs');
        }
    }

    public function assertWritable(QueryState $state): void
    {
        $this->assertNoEagerRelations($state, 'UPDATE/DELETE');
        $this->assertNoCtes($state, 'UPDATE/DELETE');
        if ($state->joins !== [] || $state->groupBy !== [] || $state->having !== []
            || $state->unions !== [] || $state->derivedFrom !== null || $state->tableAlias !== null
            || $state->projection !== [] || $state->relationCounts !== []
            || $state->distinct || $state->orderBy !== []
            || $state->limit !== null || $state->offset > 0 || $state->lockMode !== null) {
            throw new InvalidArgumentException(
                'UPDATE/DELETE only supports base-table WHERE conditions; projections/JOIN/GROUP/HAVING/UNION/alias/derived tables/ordering/pagination/row locks are not supported',
            );
        }
    }

    public function isSimpleBaseQuery(QueryState $state): bool
    {
        return $state->projection === []
            && $state->joins === []
            && $state->groupBy === []
            && $state->having === []
            && $state->unions === []
            && $state->derivedFrom === null
            && !$state->distinct
            && $state->tableAlias === null
            && $state->relationAlias === null
            && $state->relationCounts === [];
    }

    public function assertNoEagerRelations(QueryState $state, string $operation): void
    {
        if ($state->eagerRelations !== []) {
            throw new InvalidArgumentException($operation . ' does not support with() eager loading; use entity get()/first()');
        }
    }

    public function assertDeferredRelationExecution(QueryState $state): void
    {
        if ($state->buildingRelationConstraint) {
            throw new RelationException('Relation constraint closures may only declare query conditions; terminal operations such as get/rows/build/update/delete are forbidden');
        }
    }

    public function assertRelationConstraintBuilderAllowed(QueryState $state): void
    {
        if ($state->buildingRelationConstraint) {
            throw new RelationException('Relation constraints cannot rewrite the subquery structure with JOIN, UNION, or derived tables');
        }
    }

    public function assertSameGateway(Builder $other, string $context): void
    {
        if ($this->gateway !== $other->gateway()) {
            throw new InvalidArgumentException($context . ' must use the same EntityGateway connection as the parent query');
        }
    }

    /** @return array{string, QueryState} */
    private function firstSelect(string $class, QueryState $state): array
    {
        if ($state->unions === []) {
            return [$class, $state];
        }
        $first = clone $state;
        $first->unions = [];
        $first->orderBy = $first->unionFirstOrderBy ?? [];
        $first->limit = $first->unionFirstLimit;
        $first->offset = $first->unionFirstOffset;

        return [$class, $first];
    }

    /** 空 OR 分组不是用户条件；空 IN/NOT IN 仍须保留其显式恒假/恒真语义。 */
    private function hasUserCondition(QueryState $state): bool
    {
        if ($state->where !== []) {
            return true;
        }
        foreach ($state->orGroups as $group) {
            if ($this->hasGroupCondition($group)) {
                return true;
            }
        }

        return false;
    }

    private function hasGroupCondition(array $group): bool
    {
        if ($group['conditions'] !== []) {
            return true;
        }
        foreach ($group['groups'] as $nested) {
            if ($this->hasGroupCondition($nested)) {
                return true;
            }
        }

        return false;
    }

    private function baseTable(string $class): string
    {
        return $this->gateway->meta($class)->table;
    }

    /** 旧 Connection 装饰器没有能力声明时，不臆测 MySQL/PostgreSQL 方言。 */
    private function connectionDriver(): ?string
    {
        $connection = $this->gateway->connection();

        return $connection instanceof \Pixiaoka\Orm\Gateway\DriverAwareConnection
            ? $connection->driver()
            : null;
    }

    private function quote(string $identifier): string
    {
        return $this->gateway->quoteIdentifier($identifier);
    }

    private function castQueryValue(string $class, QueryState $state, string $column, mixed $value): int|float|string|bool|null
    {
        if ($value instanceof Builder) {
            throw new InvalidArgumentException('Subqueries are not allowed in scalar value positions');
        }
        if (is_array($value) || is_resource($value)) {
            throw new InvalidArgumentException('Condition values must be scalar; array/resource are not allowed');
        }
        // 只有无前缀的模型基表字段沿用模型 Caster，CTE 列是查询输出。
        if ($state->cteFrom === null && !str_contains($column, '.') && method_exists($this->gateway, 'castQueryValue')) {
            $casted = $this->gateway->castQueryValue($class, $column, $value);
            if ($casted !== null || $value === null) {
                return $casted;
            }
        }

        return $this->assertScalar($value);
    }

    private function castValue(string $class, string $column, mixed $value): int|float|string|bool|null
    {
        if (method_exists($this->gateway, 'castQueryValue')) {
            return $this->gateway->castQueryValue($class, $column, $value);
        }

        return $this->assertScalar($value);
    }

    private function resolveField(string $class, string $column): ?FieldMeta
    {
        foreach ($this->gateway->meta($class)->fields as $field) {
            if ($field->column === $column || $field->property === $column) {
                return $field;
            }
        }

        return null;
    }

    private function resolveUpdateField(string $class, string $column): FieldMeta
    {
        $field = $this->resolveField($class, $column)
            ?? throw new InvalidArgumentException('Unknown UPDATE column: ' . $column);
        if ($field->primary) {
            throw new InvalidArgumentException('UPDATE cannot modify primary key column: ' . $field->column);
        }

        return $field;
    }

    private function assertScalar(mixed $value): int|float|string|bool|null
    {
        if ($value === null || is_int($value) || is_float($value) || is_string($value) || is_bool($value)) {
            return $value;
        }
        if (is_object($value)) {
            if ($value instanceof BackedEnum) {
                return $value->value;
            }
            if ($value instanceof DateTimeInterface) {
                return $value->format('Y-m-d H:i:s');
            }
            if ($value instanceof Decimal) {
                return (string) $value;
            }
            if ($value instanceof \Stringable) {
                return (string) $value;
            }
        }
        throw new InvalidArgumentException('Unsupported bound value type: ' . get_debug_type($value));
    }
}
