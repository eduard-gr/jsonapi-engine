<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteConstraintException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use LogicException;
use PDO;
use PDOException;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\OrderByElement;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\TargetElement;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\range\RelationReference;

/**
 * Замена ребёнка связи по владению «к одному» (PATCH): удаляет текущего ребёнка владельца методом `delete()` его
 * ресурса (`Resource\DeleteInterface`). Строит `WriterBuilder` по `EntityManualReplaceNode`. Нового ребёнка
 * (`{type, lid}`) вставит `WriteJoinWriter` выше; при `null` узла связи над исполнителем нет, и удаление — всё, что
 * происходит со связью.
 *
 * Поток: операция владельца с поддеревом + `$link` → `input` → ключи владельца → если у связи стоит `replace` —
 * `SELECT <pk> FROM <главная таблица ребёнка> WHERE <relation[1]> = :parent_key ORDER BY <pk>` с условием сущности
 * (`getCondition()`) → на каждый найденный id `$resource->delete(DeleteOperation(id), [relation[1] => ключ
 * владельца])` — тот же вызов, что у `ManualDeleteResourceWriter` при `DELETE /…/{id}` → ключи владельца наверх.
 * Связи у операции нет или она без `replace` (ребёнок назван `{type, id}`: оставить или изменить) — только `input`,
 * запроса нет. Запрос только читает: всё удаление — дело метода ресурса (сервиса приложения).
 *
 * Ребёнка нет — метод не вызывается, это не ошибка. Пустые ключи от метода тоже не ошибка: ребёнка уже нет (метод
 * считает его удалённым) — он пропускается. Непустые ключи без первичного ключа — `LogicException`. У связи «один ко
 * многим» (`EntityManualReplaceJoinWriter`) правило другое: там пустые ключи — 404, потому что удаление идёт через
 * место детей. Нарушение ограничения базы в методе (`PDOException`) — `WriteConstraintException` с типом и id
 * ребёнка.
 *
 * Собственных детей удалённого ребёнка удаляет его метод или `ON DELETE CASCADE` базы. Можно ли удалять ресурс
 * ребёнка (реализует ли он `DeleteInterface`), проверил парсер по форме документа.
 *
 * Ограничения: ребёнка находит SQL, поэтому его главная таблица — сущность (`DatabaseEntitySource`) с колонкой
 * связи; ребёнка над чужим источником план не допускает. Запросов — один `SELECT` и по вызову метода на найденную
 * строку. Строка ребёнка не блокируется.
 *
 * Не путать с `EntityManualReplaceJoinWriter` — исполнителем всей связи «один ко многим»: этот только удаляет
 * ребёнка связи «к одному» и сам детей не передаёт.
 */
final readonly class EntityManualReplaceWriter implements PushExecutorInterface
{
    /**
     * @param array{0: string, 1: string}      $relation [колонка владельца, колонка ребёнка]
     * @param AbstractResource&DeleteInterface $resource ресурс ребёнка: экземпляр из контейнера зависимостей
     */
    public function __construct(
        private PDO $pdo,
        private string $name,
        private array $relation,
        private AbstractResource&DeleteInterface $resource,
        private PushExecutorInterface $input,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $keys = $this->input->push($operation, $link);
        $relationship = $operation->getRelationship(name: $this->name);
        if ($relationship === null || !$relationship->replace) {
            return $keys;
        }
        $parent_key = $keys[$this->relation[0]]
            ?? throw new LogicException("No key {$this->relation[0]} for {$this->name}");

        $entity = ModelTree::of($this->resource::class)->getRootEntity()
            ?? throw new LogicException($this->resource::class . ': invalid model');
        if (!isset($entity::getColumns()[$this->relation[1]])) {
            throw new LogicException("{$entity}: link column {$this->relation[1]} is not in the main table");
        }
        $primary = $this->resource::getPrimaryKeyColumnName();
        $select = new Select(new TargetList([new TargetElement(new ColumnReference($entity::getColumn($primary)))]));
        $select->from[] = new RelationReference(new QualifiedName(...$entity::TABLE));
        $select->where->and(new OperatorExpression(
            '=',
            new ColumnReference($entity::getColumn($this->relation[1])),
            new NamedParameter('parent_key'),
        ));
        // Условие сущности (`getCondition()`): строка таблицы вне сущности ребёнком не считается
        $condition = $entity::getCondition();
        if ($condition !== null) {
            $select->where->and($condition);
        }
        // Порядок удаления — по первичному ключу: один и тот же при каждом выполнении
        $select->order[] = new OrderByElement(new ColumnReference($entity::getColumn($primary)));

        $child_link = [$this->relation[1] => $parent_key];
        foreach (StatementRunner::run(pdo: $this->pdo, statement: $select, parameters: ['parent_key' => (int) $parent_key]) as $row) {
            $id = (int) $row[$entity::getColumn($primary)];
            try {
                $deleted = $this->resource->delete(
                    operation: new DeleteOperation(
                        resource: $this->resource::class,
                        identity: new PersistentIdentity(
                            id: $id,
                        ),
                    ),
                    link: $child_link,
                );
            } catch (PDOException $exception) {
                $constraint = WriteConstraintException::of(exception: $exception, is_delete: true) ?? throw $exception;
                throw $constraint->withResource(type: $this->resource::getType(), identity: ['id' => (string) $id]);
            }
            if ($deleted !== [] && !isset($deleted[$primary])) {
                throw new LogicException($this->resource::class . "::delete() must return the primary key {$primary} or nothing");
            }
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'relation' => $this->relation,
            'child_resource' => $this->resource::class,
            'input' => $this->input->explain(),
        ];
    }
}
