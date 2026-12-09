<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана записи: ресурс, который в этом месте только ищут — ничего в нём не меняя. Ветвь `keep` места
 * (`WriteOperationNode`): исполняет `KeepOperation` связи «к одному» (ребёнок назван `{id}` без данных). Оставленные
 * дети связи «один ко многим» сюда не приходят: их принадлежность проверяет узел связи одним запросом
 * (`AbstractEntityReplaceJoinNode`), ветви `keep` у места таких детей нет. Исполнитель — `Executor\Write\KeepEntityWriter`: один SELECT главной
 * таблицы модели.
 *
 * Поддерева таблиц у узла нет (как у `Plan\Delete\DeleteEntityNode`): нужна только строка главной таблицы — в ней
 * первичный ключ, а детям от места нужен только он (связь по владению держится за первичный ключ владельца).
 *
 * Поиск всегда выполняет движок: своей записи ресурса (`Resource\InsertInterface`, `UpdateInterface`,
 * `DeleteInterface`) для ветви `keep` нет.
 *
 * Неизменяемый, без состояния.
 */
final readonly class KeepEntityNode
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        public string $resource,
    ) {}
}
