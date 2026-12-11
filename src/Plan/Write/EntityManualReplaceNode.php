<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\Resource\DeleteInterface;

/**
 * Узел плана записи: замена ребёнка связи по владению «к одному» `name` (`certificate.delivery`). Делает одно —
 * удаляет текущего ребёнка владельца методом `delete()` его ресурса (`Resource\DeleteInterface`). Исполнитель —
 * `Executor\Write\EntityManualReplaceWriter`: текущего ребёнка выбирает запросом и передаёт в метод.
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
 * Ребёнок над чужим источником (`Model\ForeignDataSource`) этим узлом не планируется: ребёнка находит SQL по
 * таблице. Своим запросом библиотека ребёнка не удаляет — записи мимо методов ресурсов в ней нет.
 *
 * Не путать с `EntityManualReplaceJoinNode` — узлом связи «один ко многим»: тот ведёт всю связь (читает детей
 * владельца, сверяет список, отправляет операции удаления в место детей); этот только удаляет ребёнка связи «к
 * одному» и стоит рядом с обычным узлом связи.
 *
 * Неизменяемый, без состояния.
 */
final readonly class EntityManualReplaceNode
{
    /**
     * @param array{0: string, 1: string}                    $relation       [колонка владельца, колонка ребёнка]
     * @param class-string<AbstractResource&DeleteInterface> $child_resource
     */
    public function __construct(
        public string $name,
        public array $relation,
        public string $child_resource,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $input,
    ) {}
}
