<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;

/**
 * Узел плана записи: связь по владению «один ко многим» `name` у владельца, который уже есть в базе. Список связи
 * в документе — её полный состав, поэтому узел не только передаёт детей, но и приводит состав к списку. Общий предок
 * двух узлов; исполнитель — наследник `Executor\Write\AbstractEntityReplaceJoinWriter` с тем же именем.
 *
 * `parent` — владелец (или уже построенная цепочка его связей), `child` — место детей связи. Связи одного владельца —
 * левый глубокий список в порядке объявления в `getRelationships()`: владелец в самом низу, пишется первым. Отдельного
 * узла замены под связью нет: проверка списка и неназванные дети — дело самого узла связи, потому что только в нём
 * встречаются ключ владельца, весь список детей и место ребёнка.
 *
 * Два узла различаются одним — что делать с детьми владельца, которых клиент не назвал. Какой нужен связи, видно по
 * классу ресурса детей, поэтому выбирает `WritePlanner`:
 *  - `EntityManualReplaceJoinNode` — ресурс детей реализует `Resource\DeleteInterface`: операция удаления на каждого
 *    уходит в место ребёнка, удаляет метод `delete()` ресурса;
 *  - `EntityThrowIfUnlistedJoinNode` — ресурс детей `DeleteInterface` не реализует (удалять его нельзя): неназванный
 *    ребёнок — отказ 403.
 * Своим запросом библиотека детей не удаляет.
 *
 * `child` — место детей из документа (изменяемых и новых); оставленные (`KeepOperation`) в него не уходят, ветви
 * `keep` у него нет. `null` — отправлять нечего: ни у одного владельца места нет ни изменяемого, ни нового ребёнка.
 * У `EntityManualReplaceJoinNode` место есть всегда и всегда с ветвью `remove`: операции удаления создаёт исполнитель,
 * в документе их нет.
 *
 * Узел стоит там, где связь прислана хотя бы одним владельцем места, который уже есть в базе
 * (`RelationshipOperation::$replace`). Через то же место может пройти и новый владелец (вставленный ребёнок со своими
 * детьми): для него исполнитель детей в базе не ищет. Если новые все владельцы места (POST), ставится
 * `WriteJoinNode`. Связь «к одному» по владению планируется парой `WriteJoinNode` + `EntityManualReplaceNode`.
 *
 * Дети над чужим источником (`Model\ForeignDataSource`) этими узлами не планируются: детей владельца находит SQL.
 *
 * Неизменяемый, без состояния.
 */
abstract readonly class AbstractEntityReplaceJoinNode
{
    /**
     * @param array{0: string, 1: string}    $relation [колонка владельца, колонка ребёнка]
     * @param class-string<AbstractResource> $resource ресурс детей связи
     */
    public function __construct(
        public string $name,
        public array $relation,
        public string $resource,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $parent,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode|null $child,
    ) {}
}
