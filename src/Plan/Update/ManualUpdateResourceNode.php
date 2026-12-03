<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Update;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * Узел плана изменения: ресурс изменяет свою модель сам, методом `update()` (`Resource\UpdateInterface`). Пара к
 * `UpdateResourceNode`; место — ветвь `update` (`Plan\Write\WriteOperationNode`), возможно под сторожем
 * `Plan\Write\WriteLinkedKeyNode`. Исполнитель — `Executor\Update\ManualUpdateResourceWriter` (`UpdateOperation` +
 * колонки связи → `update()` ресурса → ключи).
 *
 * Лист: входа нет. У `UpdateResourceNode` под узлом — поддерево таблиц модели или чужой источник; здесь таблицы,
 * колонки и запись — дело метода ресурса. Поэтому вид источника ресурса для узла не важен, а колонки связи места
 * планировщик для этой ветви не проверяет: принадлежность родителю проверяет сам метод.
 *
 * Ставит `Plan\Write\WritePlanner` — для ресурса, чей класс реализует `UpdateInterface`, вместо
 * `UpdateResourceNode`; `Executor\Write\WriterBuilder` отображает узел в исполнителя с объектом ресурса из
 * контейнера зависимостей.
 *
 * Неизменяемый, без состояния. Что ресурс реализует `UpdateInterface`, узел не проверяет — это делает планировщик.
 */
final readonly class ManualUpdateResourceNode
{
    /**
     * @param class-string<AbstractResource&UpdateInterface> $resource
     */
    public function __construct(
        public string $resource,
    ) {}
}
