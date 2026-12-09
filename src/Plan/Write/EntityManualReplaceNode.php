<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

/**
 * Узел плана записи: замена связи по владению «к одному», ребёнок которой удаляет себя сам
 * (`Resource\DeleteInterface`).
 * Наследник `EntityReplaceNode` без своих свойств: место в плане (под `WriteJoinNode` той же связи или без него при
 * замене пустым) и правило «есть, если связь заменяет хотя бы один владелец места» — те же. Исполнитель —
 * `Executor\Write\EntityManualReplaceWriter`: неназванных детей выбирает запросом и удаляет по одному методом
 * `delete()` ресурса, а не одним `DELETE`.
 *
 * Какой из двух узлов нужен связи, видно по классу ресурса ребёнка, поэтому выбирает `WritePlanner`, а не проверка
 * в исполнителе. Ребёнок над чужим источником (`Model\ForeignDataSource`) не планируется ни тем, ни другим узлом:
 * неназванных детей находит SQL по таблице.
 *
 * Неизменяемый, без состояния.
 */
final readonly class EntityManualReplaceNode extends EntityReplaceNode
{
}
