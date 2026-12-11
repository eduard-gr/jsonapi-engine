<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Exception\WriteConstraintException;
use Ggs\JsonApiEngine\Executor\Exception\WriteInvalidAttributeException;
use Ggs\JsonApiEngine\Executor\Exception\WriteInvalidOperationException;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;
use LogicException;
use PDOException;

/**
 * Развилка места по классу операции: `InsertOperation` → вставка (ветвь `add`), `UpdateOperation` → изменение
 * (ветвь `update`), `KeepOperation` → поиск без изменения (ветвь `keep`), `DeleteOperation` → удаление (ветвь
 * `remove`). Строит `WriterBuilder` по
 * `WriteOperationNode`; ветви есть только для операций, которые встретились в месте (`WritePlanner`), операция без
 * ветви — LogicException.
 *
 * Поток: операция + `$link` → исполнитель ветви → ключи наверх (их берёт `WriteJoinWriter` для детей). Пустые ключи у
 * изменения, поиска и удаления — ресурса нет или он принадлежит другому родителю: `WriteNotFoundException` (404) с
 * типом и `id` ресурса. Под каким родителем его искали (`$link`: колонки связи и их значения), ошибка не говорит —
 * имена колонок базы клиенту не отдаются.
 *
 * Ошибка значения: метод записи ресурса — `insert()`, `update()` (`Resource\InsertInterface`,
 * `Resource\UpdateInterface`; узлы `Manual…ResourceWriter`) — бросил
 * `Resource\Exception\InvalidAttributeException` — развилка превращает его в `WriteInvalidAttributeException` (400) с типом и
 * именем ресурса (`id` или `lid`): ресурс знает только атрибут, а место — единственное, где известна и операция,
 * и то, что ветвь пишет именно её ресурс (детей пишет `WriteJoinWriter` выше).
 *
 * Отказ операции: метод записи ресурса — `insert()`, `update()`, `delete()` — бросил
 * `Resource\Exception\InvalidOperationException` (правило ресурса, обычно над несколькими ресурсами документа: метод
 * владельца видит операцию со всем поддеревом и выполняется раньше записи детей) — развилка так же превращает его в
 * `WriteInvalidOperationException` (400) с типом и именем ресурса.
 *
 * Ограничение базы: запрос метода ресурса нарушил внешний ключ, уникальность, `NOT NULL` или `CHECK` — из метода
 * вышел `PDOException` (запись выполняют сервисы и репозитории приложения, библиотека их запросов не видит).
 * Развилка превращает его в `WriteConstraintException` с типом и именем ресурса операции: внешний ключ при вставке и
 * изменении — 404, при удалении — 409, уникальность — 409, `NOT NULL` и `CHECK` — 400. `PDOException`, который не
 * нарушение известного ограничения, уходит наверх как есть. Приложение, которое само переводит ошибки базы в свои
 * исключения, этого перевода не заметит. `WriteConstraintException` от запроса самой библиотеки (`StatementRunner`)
 * получает тип и имя ресурса так же.
 */
final readonly class WriteOperationWriter implements PushExecutorInterface
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        private string $resource,
        private ?PushExecutorInterface $add,
        private ?PushExecutorInterface $update,
        private ?PushExecutorInterface $keep,
        private ?PushExecutorInterface $remove,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        try {
            return $this->getKeys(operation: $operation, link: $link);
        } catch (InvalidAttributeException $exception) {
            // Значение не принял insert() или update() ресурса: ресурс знает только атрибут, какой это
            // ресурс документа — известно здесь
            throw new WriteInvalidAttributeException(
                type: $operation->resource::getType(),
                identity: self::getIdentityMeta(operation: $operation),
                attribute: $exception->attribute,
                detail: $exception->getMessage(),
                previous: $exception,
            );
        } catch (InvalidOperationException $exception) {
            // Операцию отклонил insert(), update() или delete() ресурса: правило ресурса, а не значение атрибута
            throw new WriteInvalidOperationException(
                type: $operation->resource::getType(),
                identity: self::getIdentityMeta(operation: $operation),
                detail: $exception->getMessage(),
                previous: $exception,
            );
        } catch (WriteConstraintException $exception) {
            // Запрос ветви нарушил ограничение базы: запрос знает только таблицу, ресурс документа известен здесь
            throw $exception->withResource(
                type: $operation->resource::getType(),
                identity: self::getIdentityMeta(operation: $operation),
            );
        } catch (PDOException $exception) {
            // Запрос метода ресурса (сервиса, репозитория приложения) нарушил ограничение базы: тот же ответ клиенту.
            // Другая ошибка базы — не клиентская: уходит наверх как есть
            $constraint = WriteConstraintException::of(exception: $exception, is_delete: $operation instanceof DeleteOperation)
                ?? throw $exception;
            throw $constraint->withResource(
                type: $operation->resource::getType(),
                identity: self::getIdentityMeta(operation: $operation),
            );
        }
    }

    /**
     * Имя ресурса операции для `meta` ошибки: `id` существующего, `lid` нового; у корня POST без `lid` — пусто.
     *
     * @return array<string, string>
     */
    private static function getIdentityMeta(WriteOperation $operation): array
    {
        if (
            $operation instanceof InsertOperation
            || $operation instanceof UpdateOperation
            || $operation instanceof KeepOperation
            || $operation instanceof DeleteOperation
        ) {
            return $operation->identity?->toMeta() ?? [];
        }

        return [];
    }

    /**
     * Ключи от ветви операции; пусто у изменения, поиска и удаления — 404.
     *
     * @param array<string, mixed> $link
     * @return array<string, mixed>
     * @throws WriteNotFoundException
     */
    private function getKeys(WriteOperation $operation, array $link): array
    {
        if ($operation instanceof InsertOperation) {
            $branch = $this->add ?? throw new LogicException("{$this->resource}: no add branch in the plan");

            return $branch->push($operation, $link);
        }
        if ($operation instanceof UpdateOperation) {
            $branch = $this->update ?? throw new LogicException("{$this->resource}: no update branch in the plan");
        } elseif ($operation instanceof KeepOperation) {
            $branch = $this->keep ?? throw new LogicException("{$this->resource}: no keep branch in the plan");
        } elseif ($operation instanceof DeleteOperation) {
            $branch = $this->remove ?? throw new LogicException("{$this->resource}: no remove branch in the plan");
        } else {
            throw new LogicException('Unknown operation ' . $operation::class);
        }

        $keys = $branch->push($operation, $link);
        if ($keys === []) {
            $type = $operation->resource::getType();
            throw new WriteNotFoundException(
                type: $type,
                id: $operation->identity->id,
                // без колонок связи родителя: имена колонок базы и id родителя — не для клиента
                detail: "{$type} {$operation->identity->id} not found",
            );
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'resource' => $this->resource,
            ...array_filter([
                'add' => $this->add?->explain(),
                'update' => $this->update?->explain(),
                'keep' => $this->keep?->explain(),
                'remove' => $this->remove?->explain(),
            ]),
        ];
    }
}
