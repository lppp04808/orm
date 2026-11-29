<?php

declare(strict_types=1);

namespace Pixiaoka\Orm\Gateway;

use Pixiaoka\Orm\Entity;
use WeakMap;

/** @internal 弱引用跟踪存活实体的持久化主键，供条件写入与事务恢复使用。 */
final class EntityIdentityTracker
{
    /** @var WeakMap<Entity, array<string, int|float|string|bool|null>> */
    private WeakMap $knownIdentities;

    public function __construct()
    {
        $this->knownIdentities = new WeakMap();
    }

    /** @param array<string, int|float|string|bool|null> $identity */
    public function track(Entity $entity, array $identity): void
    {
        $this->knownIdentities[$entity] = $identity;
    }

    /** @return iterable<Entity> */
    public function known(): iterable
    {
        foreach ($this->knownIdentities as $entity => $_identity) {
            yield $entity;
        }
    }

    /** @return iterable<Entity> */
    public function knownEntities(string $class): iterable
    {
        foreach ($this->knownIdentities as $entity => $_identity) {
            if ($entity::class === $class && !$entity->isNew()) {
                yield $entity;
            }
        }
    }

    /** @return array<string, int|float|string|bool|null>|null */
    public function knownIdentity(Entity $entity): ?array
    {
        return $this->knownIdentities[$entity] ?? null;
    }

    /** @return list<array<string, int|float|string|bool|null>> */
    public function identities(string $class): array
    {
        $identities = [];
        foreach ($this->knownEntities($class) as $entity) {
            $identity = $this->knownIdentities[$entity];
            $identities[self::key($class, $identity)] = $identity;
        }

        return array_values($identities);
    }

    /** @param list<array<string, int|float|string|bool|null>> $identities */
    public function markDeleted(string $class, array $identities): void
    {
        $deletedKeys = [];
        foreach ($identities as $identity) {
            $deletedKeys[self::key($class, $identity)] = true;
        }
        if ($deletedKeys === []) {
            return;
        }
        foreach ($this->knownEntities($class) as $entity) {
            if (isset($deletedKeys[self::key($class, $this->knownIdentities[$entity])])) {
                $entity->markDeleted();
            }
        }
    }

    /** 事务结果未知时，旧对象身份不能再参与条件写入。 */
    public function forgetKnown(): void
    {
        $this->knownIdentities = new WeakMap();
    }

    /** 类型化序列化保留列边界，避免复合字符串键或标量类型拼接碰撞。 */
    public static function key(string $class, array $identity): string
    {
        ksort($identity);

        return $class . ':' . serialize($identity);
    }
}
