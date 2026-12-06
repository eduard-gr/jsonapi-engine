<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Update;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use LogicException;

/**
 * Изменение методом ресурса (`Resource\UpdateInterface`): лист дерева записи, стоит в ветви `update` места
 * (`WriteOperationWriter`) вместо `UpdateResourceWriter` с его поддеревом таблиц. Исполняет `UpdateOperation`; другая
 * операция — `LogicException`.
 *
 * Поток: `UpdateOperation` + колонки связи `$link` → `$resource->update(операция, $link)` → ключи наверх; пусто —
 * ресурса нет или он принадлежит другому родителю, наверху это 404 (`WriteOperationWriter`). В базу не пишет:
 * таблицы модели, условие сущности (`getCondition()`) и принадлежность родителю (`$link`) берёт на себя метод ресурса.
 * Движок проверяет только ответ: в непустых ключах должен быть первичный ключ ресурса, иначе `LogicException`.
 *
 * Строку из операции узел не строит и `deserialize()` ресурса не вызывает. `Resource\Exception\InvalidAttributeException` из
 * метода не перехватывает: в ошибку 400 её превращает `WriteOperationWriter` над ним.
 *
 * Ресурс — экземпляр (из контейнера зависимостей или созданный руками). Ресурс без `UPDATE` в `getMethods()` —
 * `LogicException` в конструкторе.
 *
 * Узел плана — `Plan\Update\ManualUpdateResourceNode`: его ставит `Plan\Write\WritePlanner` для ресурса с
 * `UpdateInterface`, а `Executor\Write\WriterBuilder` строит по нему этого исполнителя. Если первичный ключ ресурса — колонка связи с
 * родителем, план ставит над узлом сторожа `WriteLinkedKeyWriter`, как над обычной ветвью.
 */
final readonly class ManualUpdateResourceWriter implements PushExecutorInterface
{
    public function __construct(
        private AbstractResource&UpdateInterface $resource,
    ) {
        if (!$resource::isMethodAllowed(AbstractResource::UPDATE)) {
            throw new LogicException($resource::class . ' does not allow UPDATE');
        }
    }

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        if (!$operation instanceof UpdateOperation) {
            throw new LogicException($this->resource::class . ': update needs UpdateOperation, got ' . $operation::class);
        }

        $keys = $this->resource->update(operation: $operation, link: $link);
        $primary = $this->resource::getPrimaryKeyColumnName();
        if ($keys !== [] && !isset($keys[$primary])) {
            throw new LogicException($this->resource::class . "::update() must return the primary key {$primary} or nothing");
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return ['node' => static::class, 'resource' => $this->resource::class];
    }
}
