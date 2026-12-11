<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;

/**
 * Узел плана записи: связь по владению `name` между ресурсами, которая только передаёт детей: связь «к одному» и
 * связь «один ко многим», у которой все владельцы места новые (POST, вставленный ребёнок). Исполнитель —
 * `Executor\Write\WriteJoinWriter`. Связь «один ко многим» у владельца, который уже есть в базе, — другой узел,
 * `AbstractEntityReplaceJoinNode`: список такой связи — её полный состав.
 *
 * `parent` — владелец (или уже построенная цепочка его связей), `child` — место детей связи. Связи одного владельца —
 * левый глубокий список в порядке объявления в `getRelationships()`: владелец в самом низу, пишется первым. Узел только
 * передаёт детей: замена связи «к одному» — отдельный узел `EntityReplaceNode` (или его наследник
 * `EntityManualReplaceNode`, если ребёнок удаляет себя сам) под `parent`. У связи нет ни одного ребёнка ни у
 * одного владельца места — узла связи нет.
 *
 * Кто пишет владельца и детей — движок или метод ресурса (`Manual…ResourceNode` в ветвях места), — узлу всё равно:
 * ему нужны только ключи владельца. Под корнем агрегата, который пишет всё поддерево сам, узла связи быть не должно
 * (прототип — `example/aggregate-usecase.php`; планировщик этого пока не умеет).
 *
 * Неизменяемый, без состояния.
 */
final readonly class WriteJoinNode
{
    /**
     * @param array{0: string, 1: string} $relation [колонка владельца, колонка ребёнка]
     */
    public function __construct(
        public string $name,
        public array $relation,
        public WriteJoinNode|EntityReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $parent,
        public WriteJoinNode|EntityReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $child,
    ) {}
}
