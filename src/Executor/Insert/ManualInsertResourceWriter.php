<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Insert;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use LogicException;

/**
 * Вставка методом ресурса (`Resource\InsertInterface`): лист дерева записи, стоит в ветви `add` места
 * (`WriteOperationWriter`) вместо `InsertResourceWriter` с его поддеревом таблиц. Исполняет `InsertOperation`; другая
 * операция — `LogicException`.
 *
 * Поток: `InsertOperation` + колонки связи `$link` → `$resource->insert(операция, $link)` → ключи наверх. В базу не
 * пишет и строку не строит: таблицы модели, условие сущности (`getCondition()`) и привязку к родителю (`$link`) берёт на
 * себя метод ресурса. Движок проверяет только ответ: в ключах должен быть первичный ключ ресурса, иначе
 * `LogicException`. Колонки, по которым привязываются дети ресурса, метод тоже возвращает сам; их отсутствие узел не
 * замечает — оно всплывёт у ребёнка.
 *
 * `Resource\Exception\InvalidAttributeException` из метода узел не перехватывает: в ошибку 400 её превращает
 * `WriteOperationWriter` над ним, как у `deserialize()`.
 *
 * Ресурс — экземпляр (из контейнера зависимостей или созданный руками). Ресурс без `INSERT` в `getMethods()` —
 * `LogicException` в конструкторе.
 *
 * Узел плана — `Plan\Insert\ManualInsertResourceNode`: его ставит `Plan\Write\WritePlanner` для ресурса с
 * `InsertInterface`, а `Executor\Write\WriterBuilder` строит по нему этого исполнителя. Дерево, собранное руками
 * (`example/resource-methods.php`), ставит исполнителя само.
 */
final readonly class ManualInsertResourceWriter implements PushExecutorInterface
{
    public function __construct(
        private AbstractResource&InsertInterface $resource,
    ) {
        if (!$resource::isMethodAllowed(AbstractResource::INSERT)) {
            throw new LogicException($resource::class . ' does not allow INSERT');
        }
    }

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        if (!$operation instanceof InsertOperation) {
            throw new LogicException($this->resource::class . ': insert needs InsertOperation, got ' . $operation::class);
        }

        $keys = $this->resource->insert(operation: $operation, link: $link);
        $primary = $this->resource::getPrimaryKeyColumnName();
        if (!isset($keys[$primary])) {
            throw new LogicException($this->resource::class . "::insert() must return the primary key {$primary}");
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return ['node' => static::class, 'resource' => $this->resource::class];
    }
}
