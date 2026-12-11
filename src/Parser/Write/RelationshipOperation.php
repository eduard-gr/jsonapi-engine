<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

/**
 * Связь по владению: что сделать с детьми одного владельца. Связи нет в документе — нет и ключа в `relationships`
 * владельца, детей не трогают; связь прислана пустой — ключ есть, `children` пуст, это не одно и то же.
 *
 * Список связи to-many — её полный состав. `replace` — владелец уже есть в базе: дети владельца, которых нет среди
 * `children`, по списку лишние. Что с ними делает исполнитель, зависит от ресурса детей и решено в плане
 * (`Plan\Write\AbstractEntityReplaceJoinNode`): удаляет, либо отказывает, если удалять нельзя. `children` — уже в
 * порядке выполнения: оставленные и изменённые, затем вставки. To-one (`delivery`) — тот же список: одна операция
 * или пусто; его замену выполняет `EntityManualReplaceNode`.
 *
 * Как разбор получает операцию из идентификатора связи to-many (правила PATCH):
 *
 *     идентификатор   ресурс в included   операция
 *     {lid}           есть                InsertOperation   добавить ребёнка
 *     {id}            есть                UpdateOperation   изменить ребёнка
 *     {id}            нет                 KeepOperation     оставить как есть
 *     (не назван)                         нет операции      ребёнок по списку лишний
 *
 * Остальные сочетания — ошибка документа; пометка `meta.op` у элемента — тоже (400). Операции удаления среди
 * `children` у to-many нет: неназванных детей находит исполнитель по базе. `replace` у to-one — прислан `{lid}` или
 * `null`. У нового владельца (POST, вставленный ребёнок) `replace` не бывает: детей в базе у него нет.
 */
final readonly class RelationshipOperation
{
    /**
     * @param list<WriteOperation> $children
     */
    public function __construct(
        public bool $replace,
        public array $children,
    ) {}
}
