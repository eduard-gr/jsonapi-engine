<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Delete\DeleteEntityNode;
use Ggs\JsonApiEngine\Plan\Delete\DeleteForeignDataNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertResourceNode;
use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateResourceNode;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана записи: место дерева операций — ресурс и ветви по операциям, которые встретились у ресурсов этого места.
 * Исполнитель — `Executor\Write\WriteOperationWriter`.
 *
 * Ветви нет (`null`) — такой операции в месте нет: `add` — вставка (`Plan\Insert\InsertResourceNode`) для
 * `InsertOperation`, `update` — изменение (`Plan\Update\UpdateResourceNode`) для `UpdateOperation`, `keep` —
 * поиск без изменения (`KeepEntityNode`) для `KeepOperation`, `remove` — удаление
 * (`Plan\Delete\DeleteEntityNode`) для `DeleteOperation`. Какую ветвь выполнять для конкретного элемента, решает
 * класс его операции при выполнении.
 *
 * Ветви `update`, `keep` и `remove` могут быть обёрнуты в `WriteLinkedKeyNode`: первичный ключ ресурса места —
 * колонка связи с родителем, и id операции сверяется с ключом родителя до запроса.
 *
 * У ресурса над чужим источником (`Model\ForeignDataSource`) ветви те же, узлы свои: под `add` и `update` —
 * `InsertForeignDataNode` и `UpdateForeignDataNode` (входы узлов ресурса), `keep` — `KeepForeignDataNode`, `remove` —
 * `Plan\Delete\DeleteForeignDataNode`. Вид источника решает `WritePlanner`, сборщик только отображает узлы.
 *
 * Своя запись ресурса: у ресурса с `Resource\InsertInterface`, `UpdateInterface` или `DeleteInterface` в ветви `add`,
 * `update` или `remove` стоит лист `Plan\Insert\ManualInsertResourceNode`, `Plan\Update\ManualUpdateResourceNode`
 * или `Plan\Delete\ManualDeleteResourceNode` — операцию выполняет метод ресурса. От вида источника эти узлы не
 * зависят; каждый интерфейс заменяет только свою ветвь, `keep` всегда выполняет движок.
 *
 * Неизменяемый, без состояния.
 */
final readonly class WriteOperationNode
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        public string $resource,
        public InsertResourceNode|ManualInsertResourceNode|null $add,
        public UpdateResourceNode|ManualUpdateResourceNode|WriteLinkedKeyNode|null $update,
        public KeepEntityNode|KeepForeignDataNode|WriteLinkedKeyNode|null $keep,
        public DeleteEntityNode|DeleteForeignDataNode|ManualDeleteResourceNode|WriteLinkedKeyNode|null $remove,
    ) {}
}
