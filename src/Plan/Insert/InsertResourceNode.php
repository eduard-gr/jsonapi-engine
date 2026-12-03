<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Insert;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана вставки: граница уровней — ресурс и поддерево таблиц его модели (`input`). Исполнитель —
 * `Executor\Insert\InsertResourceWriter` (`InsertOperation` → строка «колонка модели → значение» → поддерево таблиц).
 *
 * У ресурса над чужим источником (`Model\ForeignDataSource`) вход — `InsertForeignDataNode`: строка уходит в метод
 * `insert()` источника (`Executor\Insert\InsertForeignDataWriter`).
 *
 * Ресурс, который создаёт свою модель сам (`Resource\InsertInterface`), этот узел не получает: в ветви `add` у него
 * лист `ManualInsertResourceNode` — ни строки, ни поддерева таблиц.
 *
 * Неизменяемый, без состояния. У ресурса разрешён метод `INSERT` (проверяет планировщик).
 */
final readonly class InsertResourceNode
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        public string $resource,
        public InsertEntityJoinNode|InsertEntityNode|InsertForeignDataNode $input,
    ) {}
}
