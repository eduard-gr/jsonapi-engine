<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана записи: место дерева операций — ресурс и ветви по операциям, которые встретились у ресурсов этого места.
 * Исполнитель — `Executor\Write\WriteOperationWriter`.
 *
 * Ветви нет (`null`) — такой операции в месте нет: `add` — вставка (`Plan\Insert\ManualInsertResourceNode`) для
 * `InsertOperation`, `update` — изменение (`Plan\Update\ManualUpdateResourceNode`) для `UpdateOperation`, `keep` —
 * поиск без изменения (`KeepEntityNode`) для `KeepOperation`, `remove` — удаление
 * (`Plan\Delete\ManualDeleteResourceNode`) для `DeleteOperation`. Какую ветвь выполнять для конкретного элемента,
 * решает класс его операции при выполнении.
 *
 * Ветви `update`, `keep` и `remove` могут быть обёрнуты в `WriteLinkedKeyNode`: первичный ключ ресурса места —
 * колонка связи с родителем, и id операции сверяется с ключом родителя до запроса.
 *
 * Ветви `add`, `update` и `remove` — листья: операцию выполняет метод ресурса (`insert()`, `update()`, `delete()`
 * интерфейсов `Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface`), других узлов в этих ветвях не
 * бывает — `INSERT`, `UPDATE` и `DELETE` библиотека не строит. От вида источника ресурса эти узлы не зависят: ресурс
 * над чужим источником (`Model\ForeignDataSource`) пишется так же. Ветвь `keep` — запрос библиотеки (`SELECT` по
 * главной таблице), поэтому у ресурса над чужим источником её не бывает (`WritePlanner` — LogicException).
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
        public ?ManualInsertResourceNode $add,
        public ManualUpdateResourceNode|WriteLinkedKeyNode|null $update,
        public KeepEntityNode|WriteLinkedKeyNode|null $keep,
        public ManualDeleteResourceNode|WriteLinkedKeyNode|null $remove,
    ) {}
}
