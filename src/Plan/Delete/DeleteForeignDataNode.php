<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Delete;

use Ggs\JsonApiEngine\Model\DeleteForeignDataInterface;
use Ggs\JsonApiEngine\Model\ForeignDataSource;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана удаления: ресурс над чужим источником (`Model\ForeignDataSource`). Пара к `DeleteEntityNode`; ветвь
 * `remove` места (`Plan\Write\WriteOperationNode`). Исполнитель — `Executor\Delete\DeleteForeignDataWriter`:
 * вызывает `delete()` источника. Потомков источник удаляет сам — каскада базы у него нет.
 *
 * Ставит `Plan\Write\WritePlanner`, он же проверяет, что источник реализует `DeleteForeignDataInterface`. Если
 * ресурс удаляет себя сам (`Resource\DeleteInterface`), вместо этого узла стоит `ManualDeleteResourceNode` и от
 * источника интерфейс не требуется.
 * Неизменяемый, без состояния.
 */
final readonly class DeleteForeignDataNode
{
    /**
     * @param class-string<AbstractResource>                                     $resource
     * @param class-string<ForeignDataSource&DeleteForeignDataInterface> $source   класс источника: объект даст контейнер
     */
    public function __construct(
        public string $resource,
        public string $source,
    ) {}
}
