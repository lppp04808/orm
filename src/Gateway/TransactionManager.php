<?php

declare(strict_types=1);

namespace Pixiaoka\Orm\Gateway;

use Pixiaoka\Orm\Cast\Caster;
use Pixiaoka\Orm\Context;
use Pixiaoka\Orm\Entity;
use Pixiaoka\Orm\Exception\IdentityException;
use Pixiaoka\Orm\Exception\TransactionException;
use Pixiaoka\Orm\Metadata\MetadataReader;
use Pixiaoka\Orm\Metadata\ModelMeta;
use Pixiaoka\Orm\Observability\Clock;
use Pixiaoka\Orm\Observability\EventDispatcher;
use Pixiaoka\Orm\Observability\TransactionEvent;
use Pixiaoka\Orm\Session;

/**
 * @internal 事务状态、保存点恢复和身份历史；不强持有所属 EntityGateway。
 *
 * @phpstan-type BaseEntityState array{new: bool, original: array<string, mixed>, originalPrimary?: array<string, mixed>, values: array<string, mixed>}
 * @phpstan-type EntityState array{new: bool, original: array<string, mixed>, originalPrimary?: array<string, mixed>, values: array<string, mixed>, relations?: array<string, mixed>, loadedRelations?: array<string, true>}
 * @phpstan-type IdentityMetadata array{identities: array<string, BaseEntityState>, new: array<string, list<BaseEntityState|null>>, savepoint: array<string, BaseEntityState>}
 */
final class TransactionManager
{
    /** @var \WeakMap<Context, int> 每个 Session 上下文的逻辑事务深度；物理保存点由连接维护。 */
    private \WeakMap $transactionDepthByContext;

    /** @var \WeakMap<Context, list<\WeakMap<Entity, EntityState>>> 每层保存进入前的实体状态，内层回滚只恢复当前帧。 */
    private \WeakMap $transactionFramesByContext;

    /** @var \WeakMap<Context, list<IdentityMetadata>> 插入身份历史也按保存点恢复。 */
    private \WeakMap $transactionMetadataFramesByContext;

    /** @var \WeakMap<Entity, EntityState> 外层提交/回滚恢复的最终基线；内层帧不覆盖它。 */
    private \WeakMap $outerTransactionStates;

    /** @var \WeakMap<Context, bool> 对象身份避免 Fiber 销毁后的数字 ID 重用。 */
    private \WeakMap $inTransactionByContext;

    /** @var \WeakMap<Context, \WeakMap<Entity, EntityState>> */
    private \WeakMap $txnStatesByContext;

    /** @var \WeakMap<Context, array<string, array{new: bool, original: array<string, mixed>, originalPrimary?: array<string, mixed>, values: array<string, mixed>}>> 同主键共享最外层基线，禁止中途状态覆盖。 */
    private \WeakMap $txnIdentityStates;

    /** @var \WeakMap<Context, array<string, list<array{new: bool, original: array<string, mixed>, originalPrimary?: array<string, mixed>, values: array<string, mixed>}|null>>> 同身份插入历史，回滚后按删除关系决定保留或失效。 */
    private \WeakMap $txnNewIdentities;

    /** @var \WeakMap<Entity, array{new: bool, original: array<string, mixed>, originalPrimary?: array<string, mixed>, values: array<string, mixed>}>|null 插入前身份不完整时的对象快照。 */
    private ?\WeakMap $pendingInsertStates = null;

    /** @var \WeakMap<Context, bool>|null discard 返回后读取的回滚确认，下一次事务前清理。 */
    private ?\WeakMap $confirmedRollbacks = null;

    /** @var \WeakMap<Context, float> 仅用于物理事务开始事件的耗时。 */
    private \WeakMap $txnStartedAt;

    /** @var \WeakMap<Context, TransactionException>|null 同一嵌套栈只保留首次未知事务结果。 */
    private ?\WeakMap $transactionFailuresByContext = null;

    /** @var \WeakMap<Context, TransactionException>|null discard 已清理深度，仍需把首次失败交给活动事务帧。 */
    private ?\WeakMap $discardFailures = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityIdentityTracker $identities,
        private readonly MetadataReader $metadata,
        private readonly Caster $caster,
        private readonly SqlExecutor $executor,
        private readonly EventDispatcher $events,
        private readonly Clock $clock,
    ) {
        $this->transactionDepthByContext = new \WeakMap();
        $this->transactionFramesByContext = new \WeakMap();
        $this->transactionMetadataFramesByContext = new \WeakMap();
        $this->outerTransactionStates = new \WeakMap();
        $this->inTransactionByContext = new \WeakMap();
        $this->txnStatesByContext = new \WeakMap();
        $this->txnIdentityStates = new \WeakMap();
        $this->txnNewIdentities = new \WeakMap();
        $this->pendingInsertStates ??= new \WeakMap();
        $this->txnStartedAt = new \WeakMap();
    }

    /** @throws \Throwable */
    public function run(EntityGateway $gateway, callable $func): mixed
    {
        $this->executor->assertConnectionUsable();
        $ctx = Session::context();
        $sessionName = Session::transactionName($gateway, $ctx);
        $depth = $this->transactionDepth($ctx);
        if ($depth > 0 && !$this->connection instanceof ManagedConnection) {
            // 旧装饰器没有物理保存点能力，维持原公共 transaction() 的“复用外层”契约。
            return $func();
        }
        if ($depth === 0) {
            // A top-level transaction may follow a completed discard; stale failure
            // markers must not permanently lock this Context. Poisoned connections
            // are still rejected independently by assertConnectionUsable().
            if ($this->transactionFailuresByContext !== null) {
                unset($this->transactionFailuresByContext[$ctx]);
            }
            $this->resetTransactionDepthTracking($ctx);
            Session::clearRollbackStatus($ctx, $sessionName);
            if ($this->confirmedRollbacks !== null) {
                unset($this->confirmedRollbacks[$ctx]);
            }
            if ($this->discardFailures !== null) {
                unset($this->discardFailures[$ctx]);
            }
            $this->pendingInsertStates = new \WeakMap();
            $this->inTransactionByContext[$ctx] = true;
            if ($this->connection instanceof ManagedConnection) {
                $this->outerTransactionStates = new \WeakMap();
            }
            $this->txnStatesByContext[$ctx] = $this->newTransactionStates();
            $this->txnIdentityStates[$ctx] = [];
            $this->txnNewIdentities[$ctx] = [];
            $this->txnStartedAt[$ctx] = $this->clock->now();
            $this->transactionFramesByContext[$ctx] = [];
            $this->transactionMetadataFramesByContext[$ctx] = [];
        }

        $this->pushTransactionFrame($ctx, $depth);
        $this->transactionDepthByContext[$ctx] = $depth + 1;
        $startedAt = $this->clock->now();
        $begun = false;
        $committed = false;
        $rolledBack = false;
        $discardConfirmed = false;
        $failure = null;
        $rollbackFailure = null;
        $rollbackAttempted = false;
        $discardAttempted = false;
        $commitAttempted = false;
        $result = null;
        try {
            try {
                Session::claimConnection($gateway, $ctx);
                try {
                    if (!$this->connection->beginTransaction()) {
                        throw new \RuntimeException('Failed to begin database transaction');
                    }
                    $begun = true;
                } catch (\Throwable $e) {
                    $failure = $e;
                    $this->invalidateConnection();
                    $transactionFailure = new TransactionException('begin', null, $e);
                    $this->rememberTransactionFailure($ctx, $transactionFailure);
                    $this->observeTransaction('begin', $ctx, $startedAt, $transactionFailure);
                    throw $transactionFailure;
                }
                $this->observeTransaction('begin', $ctx, $startedAt);
            } finally {
                if ($failure !== null && $depth === 0) {
                    Session::releaseConnection($gateway, $ctx);
                }
            }

            try {
                $result = $func();
                if (Session::currentContext() !== $ctx) {
                    throw new \LogicException('A transaction callback must not switch Fiber/coroutine context before committing');
                }
                $firstFailure = $this->transactionFailuresByContext[$ctx] ?? $this->discardFailures[$ctx] ?? null;
                if ($firstFailure !== null) {
                    // 内层未知结果即使被业务代码捕获，也不能被后续 RELEASE/commit 变成成功。
                    throw $firstFailure;
                }
                if ($this->transactionDepth($ctx) !== $depth + 1) {
                    if (!$this->rollbackWasConfirmed($ctx)) {
                        $this->invalidateConnection();
                        throw new \LogicException('The Session was discarded during the transaction; commit is forbidden and the connection must not be reused');
                    }
                    $discardConfirmed = true;
                    throw new \LogicException('The Session was discarded during the transaction; the work was rolled back and cannot be committed');
                }
                $commitAttempted = true;
                if (!$this->connection->commit()) {
                    throw new \RuntimeException('Failed to commit database transaction');
                }
                $committed = true;
            } catch (\Throwable $e) {
                $firstFailure = $this->transactionFailuresByContext[$ctx]
                    ?? $this->discardFailures[$ctx]
                    ?? ($e instanceof TransactionException && $this->transactionDepth($ctx) === 0 ? $e : null);
                if (!$commitAttempted && $this->rollbackWasConfirmed($ctx)) {
                    // 当前网关已确认整链回滚，透传后续业务异常。
                    $discardConfirmed = true;
                    $failure = $e;
                    throw $e;
                }
                if ($firstFailure !== null && $e !== $firstFailure) {
                    // 首个失败已使实体回滚状态不可信；保留后续业务异常，但不执行可能成功的第二次回滚。
                    $failure = $e;
                    $rollbackAttempted = true;
                    $discardAttempted = true;
                    $rollbackFailure = $firstFailure;
                    $this->invalidateConnection();
                    throw new TransactionException('rollback', $e, $firstFailure);
                }
                if ($firstFailure !== null) {
                    // 内层或提交前检查已抛出首个失败，原样穿过剩余事务栈。
                    $failure = $firstFailure;
                    $rollbackAttempted = $begun;
                    $discardAttempted = true;
                    $rollbackFailure = $firstFailure;
                    throw $firstFailure;
                }
                $failure = $e;
                if ($commitAttempted) {
                    $this->observeTransaction('commit', $ctx, $startedAt, $e);
                }
                $discardAttempted = $this->transactionDepth($ctx) === 0 && Session::rollbackAttempted($ctx, $sessionName);
                if ($this->transactionDepth($ctx) === 0 && !$discardConfirmed
                    && (!$this->rollbackWasConfirmed($ctx) || $commitAttempted)) {
                    // discard() 的未知回滚不能被逻辑深度归零误报为完整回滚成功。
                    $transactionFailure = new TransactionException(
                        'rollback',
                        $commitAttempted ? null : $e,
                        $e,
                    );
                    $this->rememberTransactionFailure($ctx, $transactionFailure);
                    $this->invalidateConnection();
                    if ($commitAttempted) {
                        $commitAttempted = false;
                        $discardAttempted = true;
                        $rollbackAttempted = true;
                        $rollbackFailure = $transactionFailure;
                    }
                    throw $transactionFailure;
                }
                if ($this->transactionDepth($ctx) === $depth + 1 && !$discardAttempted) {
                    $rollbackAttempted = true;
                    try {
                        if (!$this->connection->rollback()) {
                            throw new \RuntimeException('Failed to roll back database transaction');
                        }
                        $rolledBack = true;
                        if (!$commitAttempted) {
                            if ($depth === 0) {
                                $this->restoreOuterTransaction($ctx);
                            } else {
                                $this->restoreTransactionFrame($ctx);
                            }
                        }
                    } catch (\Throwable $rollbackError) {
                        $rollbackFailure = $rollbackError;
                        $this->invalidateConnection();
                    }
                }
                if (($rolledBack || $discardConfirmed) && !$commitAttempted) {
                    throw $failure;
                }
                $this->invalidateConnection();
                $transactionFailure = new TransactionException(
                    $commitAttempted ? 'commit' : 'rollback',
                    $commitAttempted ? null : $failure,
                    !$commitAttempted && $rollbackFailure !== null ? $rollbackFailure : $failure,
                );
                $this->rememberTransactionFailure($ctx, $transactionFailure);
                if ($rollbackAttempted) {
                    $rollbackFailure = $transactionFailure;
                }
                throw $transactionFailure;
            }
        } finally {
            if ($begun && !$committed && !$rolledBack && !$discardConfirmed) {
                $this->invalidateConnection();
            }
            if ($begun && !$committed && $rollbackAttempted && !$discardAttempted) {
                $this->observeTransaction('rollback', $ctx, $startedAt, $rolledBack ? null : $rollbackFailure);
            }
            $this->popTransactionFrame($ctx);
            if ($this->transactionDepth($ctx) === 0) {
                Session::releaseConnection($gateway, $ctx);
                $this->clearTransaction($ctx);
            }
            if ($committed) {
                $this->observeTransaction('commit', $ctx, $startedAt);
            }
        }

        return $result;
    }

    /** @internal 由 Session::discard() 调用，回滚并解除当前上下文的事务所有权。 */
    public function releaseContext(EntityGateway $gateway, Context $context): void
    {
        $active = $this->transactionDepth($context) > 0;
        $startedAt = $active
            ? ($this->txnStartedAt[$context] ?? $this->clock->now())
            : $this->clock->now();
        $transactionFailure = null;
        try {
            if ($active) {
                $rolledBack = $this->connection instanceof ManagedConnection
                    ? $this->connection->forceRollback()
                    : $this->connection->rollback();
                if (!$rolledBack) {
                    throw new \RuntimeException('Failed to roll back database transaction');
                }
                $this->restoreOuterTransaction($context);
                $this->confirmedRollbacks ??= new \WeakMap();
                $this->confirmedRollbacks[$context] = true;
            }
        } catch (\Throwable $e) {
            $transactionFailure = new TransactionException('rollback', null, $e);
        } finally {
            if ($transactionFailure !== null) {
                $this->invalidateConnection();
            }
            $this->clearTransaction($context);
            if ($transactionFailure !== null) {
                // 逻辑事务已清理，但仍在执行的回调必须看到原始回滚失败。
                $this->discardFailures ??= new \WeakMap();
                $this->discardFailures[$context] = $transactionFailure;
            }
            if ($active) {
                $this->observeTransaction('rollback', $context, $startedAt, $transactionFailure);
            }
            Session::releaseConnection($gateway, $context);
        }
        if ($transactionFailure !== null) {
            throw $transactionFailure;
        }
    }

    /** @internal Session 在清理事务状态之后读取一次确认标记。 */
    public function rollbackWasConfirmed(Context $context): bool
    {
        return $this->confirmedRollbacks !== null && isset($this->confirmedRollbacks[$context]);
    }

    /** @internal 隐式换绑不能代替调用方决定未结束事务的回滚与失败处理。 */
    public function assertSessionReplaceable(Context $context): void
    {
        if ($this->inTransactionByContext[$context] ?? false) {
            throw new \LogicException('The current Session has an active transaction; explicitly discard it and handle rollback before rebinding');
        }
    }

    /** @param array<string, int|float|string|bool|null> $identityParts */
    public function recordDeletedIdentity(string $class, array $identityParts): void
    {
        $context = Session::context();
        if ($this->inTransactionByContext[$context] ?? false) {
            $key = EntityIdentityTracker::key($class, $identityParts);
            $history = $this->txnNewIdentities[$context] ?? [];
            if (isset($history[$key])) {
                $baseline = array_pop($history[$key]);
                if ($history[$key] === []) {
                    unset($history[$key]);
                }
                $this->txnNewIdentities[$context] = $history;
                if ($baseline !== null) {
                    $identities = $this->txnIdentityStates[$context] ?? [];
                    $identities[$key] ??= $baseline;
                    $this->txnIdentityStates[$context] = $identities;
                }
            }
        }
    }

    /** @param array<string, int|float|string|bool|null> $identityParts */
    public function recordInsertedIdentity(Entity $entity, ModelMeta $meta, array $identityParts): void
    {
        $context = Session::context();
        if ($this->inTransactionByContext[$context] ?? false) {
            $key = EntityIdentityTracker::key($entity::class, $identityParts);
            $baseline = $this->txnIdentityStates[$context][$key] ?? null;
            $states = $this->txnStatesByContext[$context] ?? $this->newTransactionStates();
            $states[$entity] = $baseline ?? ($this->pendingInsertStates[$entity] ?? $entity->captureState($meta));
            $this->txnStatesByContext[$context] = $states;
            if ($this->connection instanceof ManagedConnection) {
                // 删除原行后重插会把该主键的最终回滚目标改为已提交行；
                // 同步校正此实例的外层基线，避免继续沿用插入前的新实体状态。
                $this->outerTransactionStates[$entity] = $states[$entity];
            }
            $new = $this->txnNewIdentities[$context] ?? [];
            $new[$key] ??= [];
            $new[$key][] = $baseline;
            $this->txnNewIdentities[$context] = $new;
        }
    }

    private function invalidateConnection(): void
    {
        $this->executor->invalidateConnection();
        $this->identities->forgetKnown();
    }

    private function clearTransaction(Context $context): void
    {
        $this->pendingInsertStates = new \WeakMap();
        $this->outerTransactionStates = new \WeakMap();
        if ($this->transactionFailuresByContext !== null) {
            unset($this->transactionFailuresByContext[$context]);
        }
        if ($this->discardFailures !== null) {
            unset($this->discardFailures[$context]);
        }
        unset(
            $this->transactionDepthByContext[$context],
            $this->transactionFramesByContext[$context],
            $this->transactionMetadataFramesByContext[$context],
            $this->inTransactionByContext[$context],
            $this->txnStatesByContext[$context],
            $this->txnIdentityStates[$context],
            $this->txnNewIdentities[$context],
            $this->txnStartedAt[$context],
        );
    }

    private function transactionDepth(Context $context): int
    {
        return $this->transactionDepthByContext[$context] ?? 0;
    }

    private function rememberTransactionFailure(Context $context, TransactionException $failure): void
    {
        $this->transactionFailuresByContext ??= new \WeakMap();
        $this->transactionFailuresByContext[$context] ??= $failure;
    }

    private function resetTransactionDepthTracking(Context $context): void
    {
        $this->transactionDepthByContext[$context] = 0;
    }

    /** 先快照当前状态，再写本层基线；嵌套事务不得覆盖最外层的回滚目标。 */
    private function pushTransactionFrame(Context $context, int $depth): void
    {
        // 已交付的存活对象可能在回调中被直接修改，进入事务时登记其基线。
        if ($depth === 0) {
            foreach ($this->identities->known() as $entity) {
                if (!$entity->isNew()) {
                    $this->rememberEntity($entity, $context, atTransactionStart: true);
                }
            }

            return;
        }
        $this->rememberKnownEntities($context);

        /** @var \WeakMap<Entity, EntityState> $frame */
        $frame = new \WeakMap();
        /**
         * @var Entity $entity
         */
        foreach ($this->txnStatesByContext[$context] ?? [] as $entity => $state) {
            $frame[$entity] = $entity->captureState($this->metadata->read($entity::class));
            $this->outerTransactionStates[$entity] ??= $state;
        }
        $frames = $this->transactionFramesByContext[$context] ?? [];
        $frames[] = $frame;
        $this->transactionFramesByContext[$context] = $frames;
        $metadataFrames = $this->transactionMetadataFramesByContext[$context] ?? [];
        $metadataFrames[] = [
            'identities' => $this->txnIdentityStates[$context] ?? [],
            'new' => $this->txnNewIdentities[$context] ?? [],
            'savepoint' => [],
        ];
        $this->transactionMetadataFramesByContext[$context] = $metadataFrames;
    }

    private function restoreTransactionFrame(Context $context): void
    {
        // 只使用当前保存点的对象快照，最外层基线独立保留。
        $frames = $this->transactionFramesByContext[$context] ?? [];
        $frame = end($frames);
        if ($frame instanceof \WeakMap) {
            $this->restoreFrame($frame);
        }
        $metadataFrames = $this->transactionMetadataFramesByContext[$context] ?? [];
        $metadata = end($metadataFrames);
        if (is_array($metadata)) {
            $this->txnIdentityStates[$context] = $metadata['identities'];
            $this->txnNewIdentities[$context] = $metadata['new'];
        }
    }

    /** @param \WeakMap<Entity, EntityState> $frame */
    private function restoreFrame(\WeakMap $frame): void
    {
        foreach ($frame as $entity => $state) {
            $this->restoreEntity($entity, $state);
        }
    }

    /** @param EntityState $state */
    private function restoreEntity(Entity $entity, array $state): void
    {
        $meta = $this->metadata->read($entity::class);
        $entity->restoreState($state, $meta);
        if (!$state['new']) {
            $this->identities->track($entity, $this->identityParts($entity, $meta));
        }
    }

    private function restoreOuterTransaction(Context $context): void
    {
        if ($this->connection instanceof ManagedConnection) {
            $this->restoreFrame($this->outerTransactionStates);
            $this->txnNewIdentities[$context] = [];

            return;
        }
        /**
         * @var Entity $entity
         */
        foreach ($this->txnStatesByContext[$context] ?? [] as $entity => $state) {
            $this->restoreEntity($entity, $state);
        }
    }

    private function popTransactionFrame(Context $context): void
    {
        if ($this->transactionDepth($context) === 0) {
            return;
        }
        $this->transactionDepthByContext[$context] = $this->transactionDepth($context) - 1;
        $frames = $this->transactionFramesByContext[$context] ?? [];
        $metadataFrames = $this->transactionMetadataFramesByContext[$context] ?? [];
        array_pop($frames);
        array_pop($metadataFrames);
        $this->transactionFramesByContext[$context] = $frames;
        $this->transactionMetadataFramesByContext[$context] = $metadataFrames;
        // 身份历史已在 restoreTransactionFrame() 中恢复；内层提交仍保留给外层回滚。
    }

    private function rememberKnownEntities(Context $context): void
    {
        foreach ($this->identities->known() as $entity) {
            if (!$entity->isNew()) {
                $this->rememberEntity($entity, $context);
            }
        }
    }

    /** @return \WeakMap<Entity, EntityState> */
    private function newTransactionStates(): \WeakMap
    {
        /** @var \WeakMap<Entity, EntityState> $states */
        $states = new \WeakMap();

        return $states;
    }

    public function rememberEntity(Entity $entity, ?Context $transactionContext = null, bool $atTransactionStart = false): void
    {
        $context = $transactionContext ?? Session::context();
        if (!($this->inTransactionByContext[$context] ?? false)) {
            return;
        }
        $meta = $this->metadata->read($entity::class);
        $this->rememberInSavepoints($entity, $meta, $context);
        /** @var \WeakMap<Entity, EntityState> $states */
        $states = $this->txnStatesByContext[$context] ?? $this->newTransactionStates();
        if ($this->connection instanceof ManagedConnection && !isset($states[$entity])
            && !isset($this->outerTransactionStates[$entity])) {
            $this->outerTransactionStates[$entity] = $this->captureOuterState($entity, $context, $atTransactionStart);
        }
        if (isset($states[$entity])) {
            if ($entity->isNew()) {
                $this->pendingInsertStates ??= new \WeakMap();
                $this->pendingInsertStates[$entity] = $states[$entity];
            }

            return;
        }
        $pending = $this->txnNewIdentities[$context] ?? [];
        $identities = $this->txnIdentityStates[$context] ?? [];
        $key = $this->completeIdentityKey($entity, $meta);
        if ($entity->isNew() || $key === null || !isset($pending[$key])) {
            if (!$entity->isNew()) {
                $states[$entity] = $this->captureOuterState($entity, $context, $atTransactionStart);
                if ($key !== null && !isset($identities[$key])) {
                    $identities[$key] = $this->withoutRelations($states[$entity]);
                    $this->txnIdentityStates[$context] = $identities;
                }
            } else {
                $states[$entity] = $entity->captureState($meta);
                $this->pendingInsertStates ??= new \WeakMap();
                $this->pendingInsertStates[$entity] = $states[$entity];
            }
            $this->txnStatesByContext[$context] = $states;

            return;
        }
        $states[$entity] = $identities[$key] ?? ['new' => true, 'original' => [], 'values' => $entity->captureState($meta)['values']];
        $this->txnStatesByContext[$context] = $states;
    }

    private function rememberInSavepoints(Entity $entity, ModelMeta $meta, Context $context): void
    {
        $frames = $this->transactionFramesByContext[$context] ?? [];
        if ($frames === []) {
            return;
        }
        $metadata = $this->transactionMetadataFramesByContext[$context] ?? [];
        $state = $this->persistedState($entity->captureState($meta));
        $key = $state['new'] ? null : $this->completeIdentityKey($entity, $meta);
        $history = $key === null ? [] : ($this->txnNewIdentities[$context][$key] ?? []);
        foreach ($frames as $index => $frame) {
            $baseline = $state;
            if ($key !== null) {
                if (isset($metadata[$index]['savepoint'][$key])) {
                    $baseline = $metadata[$index]['savepoint'][$key];
                } elseif ($history !== ($metadata[$index]['new'][$key] ?? [])) {
                    $baseline = ['new' => true, 'original' => [], 'values' => $state['values']];
                } else {
                    $frameMetadata = $metadata[$index];
                    $frameMetadata['savepoint'][$key] = $this->withoutRelations($state);
                    $metadata[$index] = $frameMetadata;
                }
            }
            $frame[$entity] ??= $baseline;
        }
        $this->transactionMetadataFramesByContext[$context] = $metadata;
    }

    /**
     * @param EntityState $state
     * @return EntityState
     */
    private function persistedState(array $state): array
    {
        foreach ($state['original'] + ($state['originalPrimary'] ?? []) as $property => $value) {
            $state['values'][$property] = $value;
        }

        return $state;
    }

    /**
     * @param EntityState $state
     * @return BaseEntityState
     */
    private function withoutRelations(array $state): array
    {
        unset($state['relations'], $state['loadedRelations']);

        return $state;
    }

    /** @return EntityState */
    private function captureOuterState(Entity $entity, Context $context, bool $atTransactionStart): array
    {
        $state = $entity->captureState($this->metadata->read($entity::class));
        if ($atTransactionStart) {
            // 每个已交付实例独立保留事务开始时的关系和持久化字段。
            return $this->persistedState($state);
        }
        $states = $this->txnStatesByContext[$context] ?? $this->newTransactionStates();
        if (isset($states[$entity])) {
            return $states[$entity];
        }
        if ($state['new']) {
            return $state;
        }
        $identity = $this->completeIdentityKey($entity, $this->metadata->read($entity::class));
        $identityState = $identity === null ? null : ($this->txnIdentityStates[$context][$identity] ?? null);
        $history = $identity === null ? null : ($this->txnNewIdentities[$context][$identity] ?? null);
        // 插入后再次读取会得到另一个 PHP 实例；原实体仍优先使用插入前完整快照，
        // 查询副本则保留下面的 new=true 已读取值，防止它被当成可更新的真实旧行。
        if ($history !== null && end($history) === null && isset($this->pendingInsertStates[$entity])) {
            return $this->pendingInsertStates[$entity];
        }
        if ($identityState !== null) {
            return $identityState;
        }
        // 事务内插入后再次查询会产生另一个 PHP 实例；它自己的 original
        // 只能描述事务内的新行，不能覆盖同主键插入历史中的回滚基线。
        if ($history !== null) {
            return ['new' => true, 'original' => [], 'values' => $state['values']];
        }
        if (isset($this->pendingInsertStates[$entity])) {
            return $this->pendingInsertStates[$entity];
        }
        // 首次登记可能发生在属性赋值之后，使用原始持久化值作为回滚值。
        return $this->persistedState($state);
    }

    /** @return array<string, int|float|string|bool|null> */
    private function identityParts(Entity $entity, ModelMeta $meta): array
    {
        $parts = [];
        // 事务身份记录描述已持久化的行，不能随已交付实体的当前主键变化。
        $original = $entity->takeOriginalPrimary();
        foreach ($meta->primaryKey as $field) {
            $value = $original[$field->property] ?? null;
            if ($value === null) {
                throw new IdentityException($meta->class . ' is missing persisted primary key column ' . $field->column);
            }
            $parts[$field->column] = $this->caster->toDb($meta->class, $field, $value);
        }

        return $parts;
    }

    private function completeIdentityKey(Entity $entity, ModelMeta $meta): ?string
    {
        try {
            return EntityIdentityTracker::key($entity::class, $this->identityParts($entity, $meta));
        } catch (IdentityException) {
            return null;
        }
    }

    private function observeTransaction(string $phase, Context $context, float $started, ?\Throwable $exception = null): void
    {
        $this->executor->dispatchObserved(fn () => $this->events->dispatch(new TransactionEvent(
            $phase,
            $this->executor->contextInfo($context),
            max(0.0, $this->clock->now() - $started),
            $exception === null,
            $exception === null ? null : $exception::class,
        )));
    }
}
