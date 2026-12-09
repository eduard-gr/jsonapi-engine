<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

/**
 * Узел плана записи: связь по владению «один ко многим», ресурс детей удаляет себя сам (`DELETE` и
 * `Resource\DeleteInterface`). На каждого ребёнка владельца, которого клиент не назвал, исполнитель
 * `Executor\Write\EntityManualReplaceJoinWriter` отправляет в место ребёнка операцию удаления — её выполняет метод
 * `delete()` ресурса (ветвь `remove`, `ManualDeleteResourceNode`). Поэтому `child` у этого узла есть всегда и всегда с
 * ветвью `remove`, даже когда в документе нет ни одного ребёнка.
 *
 * Наследник `AbstractEntityReplaceJoinNode` без своих свойств: место в плане, входы и правило выбора — в его
 * описании.
 *
 * Неизменяемый, без состояния.
 */
final readonly class EntityManualReplaceJoinNode extends AbstractEntityReplaceJoinNode
{
}
