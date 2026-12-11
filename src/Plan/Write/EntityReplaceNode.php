<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана записи: замена ребёнка связи по владению «к одному» `name` (`certificate.delivery`). Делает одно —
 * удаляет текущего ребёнка владельца. Исполнитель — `Executor\Write\EntityReplaceWriter`.
 *
 * Когда ставится. Документ PATCH заменяет ребёнка хотя бы у одного владельца места:
 *  - `{type, lid}` — заменить новым: узел стоит под `WriteJoinNode` той же связи как его `parent`; порядок выполнения —
 *    владелец, удаление текущего ребёнка, вставка нового;
 *  - `null` — удалить: детей нет, передавать нечего, поэтому узел стоит без узла связи над собой.
 * Ребёнок назван `{type, id}` (оставить или изменить) — узла нет, только `WriteJoinNode`. У POST узла не бывает: у
 * нового владельца удалять нечего.
 *
 * Один вход — владелец (`input`). Для какого именно владельца места выполнять удаление, говорят данные:
 * `RelationshipOperation::$replace` в дереве операций (как класс операции для ветвей `WriteOperationNode`).
 *
 * Если ресурс ребёнка удаляет себя сам (`Resource\DeleteInterface`), планировщик ставит наследника
 * `EntityManualReplaceNode`: место и смысл те же, удаление — методом ресурса. Ребёнок над чужим источником
 * (`Model\ForeignDataSource`) этим узлом не планируется: ребёнка находит SQL по таблице.
 *
 * Не путать с `EntityReplaceJoinNode`: имена отличаются одним словом, а узлы разные. Тот ведёт всю связь «один ко
 * многим» (читает детей владельца, сверяет список, удаляет неназванных, передаёт детей); этот только удаляет
 * ребёнка связи «к одному» и стоит рядом с обычным узлом связи. Связь «один ко многим» этим узлом не планируется.
 *
 * Неизменяемый, без состояния.
 */
readonly class EntityReplaceNode
{
    /**
     * @param array{0: string, 1: string} $relation       [колонка владельца, колонка ребёнка]
     * @param class-string<AbstractResource>      $child_resource
     */
    public function __construct(
        public string $name,
        public array $relation,
        public string $child_resource,
        public WriteJoinNode|EntityReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $input,
    ) {}
}
