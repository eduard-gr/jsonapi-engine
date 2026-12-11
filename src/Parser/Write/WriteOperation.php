<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Операция над одним ресурсом: узел дерева, которое выдаёт разбор (`WriteDocumentParser`). Вид операции — класс:
 * `InsertOperation`, `UpdateOperation`, `KeepOperation`, `DeleteOperation`; у каждого только те свойства, которые у
 * операции бывают.
 *
 * Общее у всех — описание ресурса: по нему строится место плана. Указателя на место в документе у операций нет:
 * ошибка выполнения называет ресурс типом и `id` (в `meta` ошибки), а они у операции есть.
 */
abstract readonly class WriteOperation
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        public string $resource,
    ) {}

    /**
     * Связь по владению `name` этой операции; null — связи нет в документе (детей не трогают) или у операции связей
     * не бывает (`KeepOperation`, `DeleteOperation`). Узлы связей плана проходят все операции места, поэтому
     * спрашивают так, а не по классу операции.
     */
    public function getRelationship(string $name): ?RelationshipOperation
    {
        return null;
    }

    /**
     * Есть ли у операции дети в связи `name` — операции связанных ресурсов: новые, изменяемые, оставленные
     * (`KeepOperation`) дети по владению либо цель ссылки, которую документ изменяет через владельца. Связи нет в
     * документе или она прислана пустой (пустой список, `null` у связи «к одному») — детей нет; ссылка на
     * существующий ресурс (`references`) — не ребёнок. У `KeepOperation` и `DeleteOperation` детей не бывает.
     *
     * Новая цель ссылки (`{type, lid}` у связи `OneToOne` нового ресурса) в дереве, которое выдал парсер, — ребёнок:
     * `true`. Но до кода самого ресурса она доходит уже ссылкой: цель записана раньше него, и исполнитель
     * (`Executor\Insert\InsertReferenceJoinWriter`) отдаёт ему копию операции, где связь лежит в `references`, — в
     * `insert()` ресурса метод для такой связи вернёт `false`.
     */
    public function hasChildren(string $name): bool
    {
        return ($this->getRelationship(name: $name)?->children ?? []) !== [];
    }
}
