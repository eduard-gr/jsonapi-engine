<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

/**
 * Узел плана записи: связь по владению «один ко многим», у ресурса детей нет `DELETE`. Исполнитель
 * `Executor\Write\EntityThrowIfUnlistedJoinWriter` ничего не удаляет: ребёнок владельца, которого клиент не назвал, —
 * отказ 403 (`WriteForbiddenException`). Полный список проходит.
 *
 * Наследник `AbstractEntityReplaceJoinNode` без своих свойств: место в плане, входы и правило выбора — в его
 * описании.
 *
 * Неизменяемый, без состояния.
 */
final readonly class EntityThrowIfUnlistedJoinNode extends AbstractEntityReplaceJoinNode
{
}
