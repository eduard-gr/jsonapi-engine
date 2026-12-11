<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Insert;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\InsertInterface;

/**
 * Узел плана вставки: ресурс создаёт свою модель сам, методом `insert()` (`Resource\InsertInterface`).
 * Единственный лист ветви `add` (`Plan\Write\WriteOperationNode`): своего `INSERT` библиотека не строит.
 * Исполнитель — `Executor\Insert\ManualInsertResourceWriter` (`InsertOperation` + колонки связи → `insert()`
 * ресурса → ключи).
 *
 * Лист: входа нет — таблицы, колонки и запись — дело метода ресурса, плану о них знать нечего. Поэтому вид
 * источника ресурса (`DatabaseEntitySource` или `ForeignDataSource`) для узла не важен.
 *
 * Ставит `Plan\Write\WritePlanner` — в ветвь `add` места; ресурс обязан реализовать `InsertInterface` (интерфейс и
 * есть разрешение создавать). `Executor\Write\WriterBuilder` отображает узел в исполнителя с объектом ресурса из
 * контейнера зависимостей.
 *
 * Неизменяемый, без состояния. Что ресурс реализует `InsertInterface`, узел не проверяет — это делает планировщик.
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
