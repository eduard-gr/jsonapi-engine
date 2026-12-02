<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Insert;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\InsertInterface;

/**
 * Узел плана вставки: ресурс создаёт свою модель сам, методом `insert()` (`Resource\InsertInterface`). Пара к
 * `InsertResourceNode`; место — ветвь `add` (`Plan\Write\WriteOperationNode`). Исполнитель —
 * `Executor\Insert\ManualInsertResourceWriter` (`InsertOperation` + колонки связи → `insert()` ресурса → ключи).
 *
 * Лист: входа нет. У `InsertResourceNode` под узлом — поддерево таблиц модели или чужой источник; здесь таблицы,
 * колонки и запись — дело метода ресурса, плану о них знать нечего. Поэтому вид источника ресурса
 * (`DatabaseEntitySource` или `ForeignDataSource`) для узла не важен.
 *
 * Ставит `Plan\Write\WritePlanner` — для ресурса, чей класс реализует `InsertInterface`, вместо `InsertResourceNode`;
 * `Executor\Write\WriterBuilder` отображает узел в исполнителя с объектом ресурса из контейнера зависимостей.
 *
 * Неизменяемый, без состояния. Что ресурс реализует `InsertInterface` и разрешает `INSERT` (`AbstractResource::getMethods()`), узел
 * не проверяет — это делает планировщик.
 */
final readonly class ManualInsertResourceNode
{
    /**
     * @param class-string<AbstractResource&InsertInterface> $resource
     */
    public function __construct(
        public string $resource,
    ) {}
}
