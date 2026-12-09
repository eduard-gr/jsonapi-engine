<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

/**
 * Узел плана записи: связь по владению «один ко многим», у ресурса детей есть `DELETE`, своего метода `delete()`
 * нет. Детей владельца, которых клиент не назвал, исполнитель `Executor\Write\EntityReplaceJoinWriter` удаляет сам,
 * одним `DELETE`; в место ребёнка удаление не уходит.
 *
 * Наследник `AbstractEntityReplaceJoinNode` без своих свойств: место в плане, входы и правило выбора — в его
 * описании.
 *
 * Неизменяемый, без состояния.
 */
final readonly class EntityReplaceJoinNode extends AbstractEntityReplaceJoinNode
{
}
