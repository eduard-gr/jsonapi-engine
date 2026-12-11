<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Delete;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;

/**
 * Узел плана удаления: ресурс удаляет свою модель сам, методом `delete()` (`Resource\DeleteInterface`).
 * Единственный лист ветви `remove` (`Plan\Write\WriteOperationNode`), возможно под сторожем
 * `Plan\Write\WriteLinkedKeyNode`: своего `DELETE` библиотека не строит. Исполнитель —
 * `Executor\Delete\ManualDeleteResourceWriter` (`DeleteOperation` + колонки связи → `delete()` ресурса → ключи).
 *
 * Лист: входа нет — таблицы, колонки и запись — дело метода ресурса. Вид источника ресурса (`DatabaseEntitySource`
 * или `ForeignDataSource`) для узла не важен, а колонки связи места планировщик для этой ветви не проверяет:
 * принадлежность родителю проверяет сам метод.
 *
 * Ставит `Plan\Write\WritePlanner` — в ветвь `remove` места; ресурс обязан реализовать `DeleteInterface` (интерфейс
 * и есть разрешение удалять). `Executor\Write\WriterBuilder` отображает узел в исполнителя с объектом ресурса из
 * контейнера зависимостей. Детей такого ресурса при записи связи удаляет тот же метод: неназванных в списке «один ко
 * многим» — через этот узел в месте детей (`Plan\Write\EntityManualReplaceJoinNode`), текущего ребёнка при замене
 * связи «к одному» — `Plan\Write\EntityManualReplaceNode`.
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
