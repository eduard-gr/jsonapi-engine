<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Database;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use LogicException;
use PDO;
use sad_spirit\pg_builder\SqlBuilderWalker;

/**
 * Помощник фикстур тестов и ресурсов примеров: запись ресурса над ОДНОЙ таблицей простым SQL. Библиотека записи в базу не выполняет —
 * её делает метод ресурса; чтобы каждая фикстура не повторяла один и тот же `INSERT`, её методы `insert()`,
 * `update()`, `delete()` (трейты `InsertsMainTable`, `UpdatesMainTable`, `DeletesMainTable`) вызывают этот класс.
 * Частью библиотеки не является и в `src` не переносится: это то, что в приложении делают его сервисы и репозитории.
 *
 * Что умеет: главная таблица модели ресурса; колонки — из описания (атрибут над одной колонкой, ссылка по внешнему
 * ключу — колонка `relation[0]`), значение атрибута типа `json` пишется текстом JSON; колонки связи с родителем
 * (`$link`) при вставке записываются, при изменении и удалении стоят в `WHERE` — чужая строка «не найдена»; условие
 * сущности (`getCondition()`) стоит в `WHERE` изменения и удаления.
 *
 * Чего не умеет нарочно: модель из нескольких таблиц (колонка вне главной таблицы — `LogicException`), составной
 * атрибут. Такой ресурс пишет свои методы сам; из этого класса он может взять строку из операции (`getRow()`) и
 * запросы к одной таблице (`insertRow()`, `updateRow()`, `deleteRow()`, `isFound()`).
 */
final class MainTableWriter
{
    /**
     * @param array<string, mixed> $link
     * @return array<string, mixed> ключи вставленной строки: колонки связи и первичный ключ
     */
    public static function insert(PDO $pdo, AbstractResource $resource, InsertOperation $operation, array $link): array
    {
        $entity = self::getEntity(resource: $resource);
        $row = self::getMainRow(resource: $resource, entity: $entity, attributes: $operation->attributes, references: $operation->references);

        // Ключи вставленной строки: колонки связи с родителем и первичный ключ
        return [...$link, $resource::getPrimaryKeyColumnName() => self::insertRow(pdo: $pdo, entity: $entity, row: [...$row, ...$link])];
    }

    /**
     * @param array<string, mixed> $link
     * @return array<string, mixed> первичный ключ строки; пусто — строки нет (или она под другим родителем)
     */
    public static function update(PDO $pdo, AbstractResource $resource, UpdateOperation $operation, array $link): array
    {
        $entity = self::getEntity(resource: $resource);
        $primary = $resource::getPrimaryKeyColumnName();
        $key = [$primary => $operation->identity->id, ...$link];
        if (!self::isFound(pdo: $pdo, entity: $entity, key: $key)) {
            return [];
        }
        $row = self::getMainRow(resource: $resource, entity: $entity, attributes: $operation->attributes, references: $operation->references);
        self::updateRow(pdo: $pdo, entity: $entity, key: $key, row: $row);

        return [$primary => $operation->identity->id];
    }

    /**
     * @param array<string, mixed> $link
     * @return array<string, mixed> первичный ключ удалённой строки; пусто — строки нет (или она под другим родителем)
     */
    public static function delete(PDO $pdo, AbstractResource $resource, DeleteOperation $operation, array $link): array
    {
        $primary = $resource::getPrimaryKeyColumnName();
        $key = [$primary => $operation->identity->id, ...$link];

        return self::deleteRow(pdo: $pdo, entity: self::getEntity(resource: $resource), key: $key)
            ? [$primary => $operation->identity->id]
            : [];
    }

    /**
     * Строка «колонка модели → значение» из присланных атрибутов и ссылок — по всем таблицам модели.
     *
     * @return array<string, mixed>
     */
    public static function getRow(AbstractResource $resource, AttributeValues $attributes, ReferenceValues $references): array
    {
        $row = [];
        foreach ($attributes->toArray() as $name => $value) {
            $attribute = $resource::getAttribute($name) ?? throw new LogicException($resource::class . ": unknown attribute {$name}");
            if ($attribute->isComposite()) {
                throw new LogicException($resource::class . ": composite attribute {$name} is written by the resource's own code");
            }
            $row[$attribute->column ?? $name] = $value;
        }
        foreach ($references->toArray() as $name => $identity) {
            $relationship = $resource::getRelationship($name) ?? throw new LogicException($resource::class . ": unknown relationship {$name}");
            $row[$relationship->relation[0]] = $identity?->id;
        }

        return $row;
    }

    /**
     * `INSERT` строки в таблицу сущности.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @param array<string, mixed>               $row колонка сущности → значение
     * @return int первичный ключ строки; 0 — у сущности без первичного ключа
     */
    public static function insertRow(PDO $pdo, string $entity, array $row): int
    {
        $table = $entity::getTableName();
        $names = array_map(static fn(string $column): string => $entity::getColumn($column), array_keys($row));
        $sql = $row === []
            ? "insert into {$table} default values"
            : "insert into {$table} (" . implode(', ', $names) . ') values (' . implode(', ', array_map(static fn(string $name): string => ":{$name}", $names)) . ')';
        $parameters = array_combine($names, array_map(self::getStored(...), array_values($row)));
        if (!$entity::isPrimaryKeyDeclared()) {
            $pdo->prepare($sql)->execute($parameters);

            return 0;
        }
        $statement = $pdo->prepare("{$sql} returning {$entity::getColumn($entity::getPrimaryKeyColumnName())}");
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    /**
     * `UPDATE` строк сущности по ключу; пустая строка значений — запроса нет.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @param array<string, mixed>               $key колонка сущности → значение: первичный ключ, колонки связи
     * @param array<string, mixed>               $row колонка сущности → новое значение
     * @return int сколько строк подошло под ключ
     */
    public static function updateRow(PDO $pdo, string $entity, array $key, array $row): int
    {
        if ($row === []) {
            return 0;
        }
        [$where, $parameters] = self::getCondition(entity: $entity, key: $key);
        $assignments = [];
        foreach ($row as $column => $value) {
            $assignments[] = "{$entity::getColumn($column)} = :set_{$entity::getColumn($column)}";
            $parameters["set_{$entity::getColumn($column)}"] = self::getStored(value: $value);
        }
        $statement = $pdo->prepare("update {$entity::getTableName()} set " . implode(', ', $assignments) . " where {$where} returning 1");
        $statement->execute($parameters);

        return \count($statement->fetchAll());
    }

    /**
     * `DELETE` строки сущности по ключу.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @param array<string, mixed>               $key
     * @return bool строка была
     */
    public static function deleteRow(PDO $pdo, string $entity, array $key): bool
    {
        [$where, $parameters] = self::getCondition(entity: $entity, key: $key);
        $statement = $pdo->prepare("delete from {$entity::getTableName()} where {$where} returning 1");
        $statement->execute($parameters);

        return $statement->fetchAll() !== [];
    }

    /**
     * Есть ли строка сущности с таким ключом.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @param array<string, mixed>               $key
     */
    public static function isFound(PDO $pdo, string $entity, array $key): bool
    {
        [$where, $parameters] = self::getCondition(entity: $entity, key: $key);
        $statement = $pdo->prepare("select 1 from {$entity::getTableName()} where {$where}");
        $statement->execute($parameters);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Строка ресурса над одной таблицей: все её колонки лежат в главной таблице.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @return array<string, mixed>
     */
    private static function getMainRow(AbstractResource $resource, string $entity, AttributeValues $attributes, ReferenceValues $references): array
    {
        $row = self::getRow(resource: $resource, attributes: $attributes, references: $references);
        foreach (array_keys($row) as $column) {
            if (!isset($entity::getColumns()[$column])) {
                throw new LogicException($resource::class . ": column {$column} is not in the main table, the resource writes itself");
            }
        }

        return $row;
    }

    /**
     * Условие «эта строка этого родителя в этой сущности»: колонки ключа и условие сущности (`getCondition()`).
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @param array<string, mixed>               $key
     * @return array{0: string, 1: array<string, mixed>} текст условия и параметры
     */
    private static function getCondition(string $entity, array $key): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($key as $column => $value) {
            $conditions[] = "{$entity::getColumn($column)} = :key_{$entity::getColumn($column)}";
            $parameters["key_{$entity::getColumn($column)}"] = $value;
        }
        $condition = $entity::getCondition();
        if ($condition !== null) {
            $conditions[] = '(' . $condition->dispatch(new SqlBuilderWalker()) . ')';
        }

        return [implode(' and ', $conditions), $parameters];
    }

    /**
     * Значение для колонки: список и объект — текстом JSON, логическое — числом (SQLite), остальное как есть.
     */
    private static function getStored(mixed $value): mixed
    {
        if (\is_array($value) || \is_object($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return \is_bool($value) ? (int) $value : $value;
    }

    /**
     * @return class-string<DatabaseEntitySource>
     */
    private static function getEntity(AbstractResource $resource): string
    {
        return ModelTree::of($resource::class)->getRootEntity()
            ?? throw new LogicException($resource::class . ': a resource over a foreign data source writes itself');
    }
}
