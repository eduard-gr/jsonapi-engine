<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Delete;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;

/**
 * Узел плана удаления: ресурс удаляет свою модель сам, методом `delete()` (`Resource\DeleteInterface`). Пара к
 * `DeleteEntityNode` и `DeleteForeignDataNode`; место — ветвь `remove` (`Plan\Write\WriteOperationNode`), возможно
 * под сторожем `Plan\Write\WriteLinkedKeyNode`. Исполнитель — `Executor\Delete\ManualDeleteResourceWriter`
 * (`DeleteOperation` + колонки связи → `delete()` ресурса → ключи).
 *
 * Лист. Вид источника ресурса для узла не важен, а колонки связи места планировщик для этой ветви не проверяет:
 * принадлежность родителю проверяет сам метод.
 *
 * Ставит `Plan\Write\WritePlanner` — для ресурса, чей класс реализует `DeleteInterface`, вместо `DeleteEntityNode`
 * или `DeleteForeignDataNode`; `Executor\Write\WriterBuilder` отображает узел в исполнителя с объектом ресурса из
 * контейнера зависимостей. Для полной замены связи на такой ресурс планировщик ставит
 * `Plan\Write\EntityManualReplaceNode` вместо `EntityReplaceNode`: неназванных детей удаляет тот же метод.
 *
 * Неизменяемый, без состояния. Что ресурс реализует `DeleteInterface`, узел не проверяет — это делает планировщик.
 */
final readonly class ManualDeleteResourceNode
{
    /**
     * @param class-string<AbstractResource&DeleteInterface> $resource
     */
    public function __construct(
        public string $resource,
    ) {}
}
