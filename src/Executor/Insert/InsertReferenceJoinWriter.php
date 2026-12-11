<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Insert;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use LogicException;

/**
 * Создание ресурса места вместе с новой целью его связи-ссылки: операция цели из связи `name` → `target`, затем
 * операция ресурса места с идентификатором цели в ссылках → `owner`. Строит `WriterBuilder` по
 * `Plan\Insert\InsertReferenceJoinNode`. Сам в базу не пишет.
 *
 * Поток: `InsertOperation` ресурса места с `InsertOperation` цели в связи `name` → `target` (без привязки: `$link`
 * пуст, родителя у цели нет) → ключи цели → копия операции ресурса места: связь `name` — ссылка на созданную цель в
 * `references`, операции цели в `relationships` больше нет → `owner` (с привязкой `$link` места) → ключи ресурса
 * места наверх. В связи нет новой цели (ссылка на существующий ресурс лежит в `references`, или связи нет вовсе) —
 * операция идёт в `owner` как есть.
 *
 * Ресурс места получает новую цель так же, как существующую: `references->getId(name)` — число. Его код — запись
 * движком по строке или `insert()` ресурса — один для обоих случаев; что цель создана этим же запросом, он не знает,
 * и `hasChildren(name)` у его операции — false.
 *
 * Порядок обратный `Executor\Write\WriteJoinWriter`: там владелец даёт ключ детям, здесь цель даёт ключ ресурсу
 * места. Следствие: отказ места ресурса (значение, правило его `insert()`, ограничение базы) приходит, когда цель и
 * её дети уже записаны, — их отменяет откат транзакции вызывающего; внешние действия метода цели откат не вернёт.
 * Наверх идут только ключи ресурса места: идентификатор созданной цели клиент из ответа не узнает.
 */
final readonly class InsertReferenceJoinWriter implements PushExecutorInterface
{
    /**
     * @param string                      $name     имя связи у ресурса места
     * @param array{0: string, 1: string} $relation [колонка ссылки у ресурса места, первичный ключ цели]
     */
    public function __construct(
        private string $name,
        private array $relation,
        private PushExecutorInterface $owner,
        private PushExecutorInterface $target,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $child = $operation->getRelationship(name: $this->name)?->children[0] ?? null;
        if ($child === null) {
            return $this->owner->push($operation, $link);
        }
        if (!$operation instanceof InsertOperation || !$child instanceof InsertOperation) {
            throw new LogicException("{$this->name}: a new reference target is created only together with a new resource");
        }

        // 1. Цель: у неё нет родителя — привязки нет
        $keys = $this->target->push($child, []);
        $target_id = $keys[$this->relation[1]]
            ?? throw new LogicException("No key {$this->relation[1]} of the target of {$this->name}");

        // 2. Ресурс места: новая цель для него — обычная ссылка
        return $this->owner->push(
            new InsertOperation(
                resource: $operation->resource,
                identity: $operation->identity,
                attributes: $operation->attributes,
                references: new ReferenceValues(
                    values: [
                        ...$operation->references->toArray(),
                        $this->name => new PersistentIdentity(
                            id: (int) $target_id,
                        ),
                    ],
                ),
                relationships: array_diff_key($operation->relationships, [$this->name => true]),
            ),
            $link,
        );
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'relation' => $this->relation,
            'target' => $this->target->explain(),
            'owner' => $this->owner->explain(),
        ];
    }
}
