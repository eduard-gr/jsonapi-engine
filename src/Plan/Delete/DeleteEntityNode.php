<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Delete;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана удаления: ресурс. Исполнитель — `Executor\Delete\DeleteEntityWriter`: удаляет строку главной
 * таблицы модели, всё зависимое — каскад базы. Ветвь `remove` места (`Plan\Write\WriteOperationNode`).
 *
 * Поддерева таблиц нет: присоединённые таблицы модели движок не удаляет. Пары по виду записи: ресурс над чужим
 * источником — `DeleteForeignDataNode`, ресурс, который удаляет себя сам (`Resource\DeleteInterface`), —
 * `ManualDeleteResourceNode`; выбирает `Plan\Write\WritePlanner`. Неизменяемый, без состояния.
 */
final readonly class DeleteEntityNode
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        public string $resource,
    ) {}
}
