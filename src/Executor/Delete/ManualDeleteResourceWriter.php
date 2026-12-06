<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Delete;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use LogicException;

/**
 * Удаление методом ресурса (`Resource\DeleteInterface`): лист дерева записи, стоит в ветви `remove` места
 * (`WriteOperationWriter`) вместо `DeleteEntityWriter`. Исполняет `DeleteOperation`; другая операция — `LogicException`.
 *
 * Поток: `DeleteOperation` + колонки связи `$link` → `$resource->delete(операция, $link)` → ключи наверх; пусто —
 * ресурса нет или он принадлежит другому родителю, наверху это 404 (`WriteOperationWriter`). В базу не пишет:
 * таблицы модели, условие сущности (`getCondition()`) и принадлежность родителю (`$link`) берёт на себя метод ресурса.
 * Движок проверяет только ответ: в непустых ключах должен быть первичный ключ ресурса, иначе `LogicException`.
 *
 * Потомков ресурса узел не трогает: их убирает метод или каскад базы.
 *
 * Ресурс — экземпляр (из контейнера зависимостей или созданный руками). Ресурс без `DELETE` в `getMethods()` —
 * `LogicException` в конструкторе.
 *
 * Узел плана — `Plan\Delete\ManualDeleteResourceNode`: его ставит `Plan\Write\WritePlanner` для ресурса с
 * `DeleteInterface`, а `Executor\Write\WriterBuilder` строит по нему этого исполнителя. Если первичный ключ ресурса — колонка связи с
 * родителем, план ставит над узлом сторожа `WriteLinkedKeyWriter`, как над обычной ветвью.
 */
final readonly class ManualDeleteResourceWriter implements PushExecutorInterface
{
    public function __construct(
        private AbstractResource&DeleteInterface $resource,
    ) {
        if (!$resource::isMethodAllowed(AbstractResource::DELETE)) {
            throw new LogicException($resource::class . ' does not allow DELETE');
        }
    }

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        if (!$operation instanceof DeleteOperation) {
            throw new LogicException($this->resource::class . ': delete needs DeleteOperation, got ' . $operation::class);
        }

        $keys = $this->resource->delete(operation: $operation, link: $link);
        $primary = $this->resource::getPrimaryKeyColumnName();
        if ($keys !== [] && !isset($keys[$primary])) {
            throw new LogicException($this->resource::class . "::delete() must return the primary key {$primary} or nothing");
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return ['node' => static::class, 'resource' => $this->resource::class];
    }
}
