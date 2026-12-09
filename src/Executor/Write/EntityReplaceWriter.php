<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use LogicException;
use PDO;
use sad_spirit\pg_builder\Delete;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\expressions\InExpression;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\ExpressionList;
use sad_spirit\pg_builder\nodes\range\UpdateOrDeleteTarget;

/**
 * Замена связи по владению «к одному» (PATCH): прислан `lid` или `null` — текущий ребёнок владельца удаляется (нового
 * вставит `WriteJoinWriter` выше). Связь «один ко многим» этот исполнитель больше не выполняет: её список — полный
 * состав, проверку и удаление неназванных делает сам узел связи (`AbstractEntityReplaceJoinWriter`). Условие
 * «кроме названных» в запросе осталось общим и для связи «к одному» всегда пусто.
 *
 * Поток: операция с поддеревом + `$link` → `input` → ключи владельца → если у связи `replace` — `DELETE FROM
 * <главная таблица ребёнка> WHERE <relation[1]> = :parent AND <pk> NOT IN (id названных детей)` (без названных — все
 * дети владельца) → те же ключи наверх. Связи у операции нет или она без `replace` (ребёнок назван `{id}`: оставить
 * или изменить) — только `input`. Названные дети — операции с `id`: `UpdateOperation` и `KeepOperation`.
 *
 * Собственных детей удалённого ребёнка удаляет `ON DELETE CASCADE` базы.
 *
 * Ребёнка, чей ресурс удаляет себя сам (`Resource\DeleteInterface`), одним запросом удалять нельзя — метод
 * `delete()` остался бы в стороне. Для такой связи план ставит наследника `EntityManualReplaceWriter` (узел
 * `EntityManualReplaceNode`): условие то же, но неназванные дети выбираются и удаляются методом ресурса.
 */
readonly class EntityReplaceWriter implements PushExecutorInterface
{
    /**
     * @param array{0: string, 1: string} $relation       [колонка владельца, колонка ребёнка]
     * @param class-string<AbstractResource>      $child_resource
     */
    public function __construct(
        protected PDO $pdo,
        protected string $name,
        protected array $relation,
        protected string $child_resource,
        protected PushExecutorInterface $input,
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

        $entity = ModelTree::of($this->child_resource)->getRootEntity()
            ?? throw new LogicException("{$this->child_resource}: invalid model");
        if (!isset($entity::getColumns()[$this->relation[1]])) {
            throw new LogicException("{$entity}: link column {$this->relation[1]} is not in the main table");
        }
        $listed = [];
        foreach ($relationship->children as $child) {
            if ($child instanceof UpdateOperation || $child instanceof KeepOperation) {
                $listed[] = $child->identity->id;
            }
        }

        $this->remove(entity: $entity, parent_key: (int) $parent_key, listed: $listed);

        return $keys;
    }

    /**
     * Удаляет неназванных детей владельца: один `DELETE` по главной таблице ребёнка. Наследник
     * `EntityManualReplaceWriter` удаляет их по одному методом ресурса.
     *
     * @param class-string<DatabaseEntitySource> $entity главная таблица ребёнка
     * @param list<int>                          $listed id названных детей
     */
    protected function remove(string $entity, int $parent_key, array $listed): void
    {
        $delete = new Delete(new UpdateOrDeleteTarget(new QualifiedName(...$entity::TABLE)));
        $parameters = $this->addConditions(statement: $delete, entity: $entity, parent_key: $parent_key, listed: $listed);
        StatementRunner::run(pdo: $this->pdo, statement: $delete, parameters: $parameters);
    }

    /**
     * Условие «неназванные дети владельца» в `WHERE` запроса: `<relation[1]> = :parent_key`, условие
     * сущности (`getCondition()`) и `<pk> NOT IN (названные)`.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @param list<int>                          $listed
     * @return array<string, mixed> параметры запроса
     */
    protected function addConditions(Delete|Select $statement, string $entity, int $parent_key, array $listed): array
    {
        $statement->where->and(new OperatorExpression(
            '=',
            new ColumnReference($entity::getColumn($this->relation[1])),
            new NamedParameter('parent_key'),
        ));
        $parameters = ['parent_key' => $parent_key];
        // Условие сущности (`getCondition()`): строка таблицы вне сущности не удалится
        $condition = $entity::getCondition();
        if ($condition !== null) {
            $statement->where->and($condition);
        }
        if ($listed !== []) {
            $statement->where->and(new InExpression(
                new ColumnReference($entity::getColumn($this->child_resource::getPrimaryKeyColumnName())),
                new ExpressionList(array_map(
                    static fn(int $position): NamedParameter => new NamedParameter("listed_{$position}"),
                    array_keys($listed),
                )),
                true,
            ));
            foreach ($listed as $position => $id) {
                $parameters["listed_{$position}"] = $id;
            }
        }

        return $parameters;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'relation' => $this->relation,
            'child_resource' => $this->child_resource,
            'input' => $this->input->explain(),
        ];
    }
}
