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
 * Замена ребёнка связи по владению «к одному» (PATCH): удаляет текущего ребёнка владельца. Строит `WriterBuilder`
 * по `EntityReplaceNode`. Нового ребёнка (`{type, lid}`) вставит `WriteJoinWriter` выше; при `null` узла связи над
 * исполнителем нет, и удаление — всё, что происходит со связью.
 *
 * Поток: операция владельца с поддеревом + `$link` → `input` → ключи владельца → если у связи стоит `replace` —
 * `DELETE FROM <главная таблица ребёнка> WHERE <relation[1]> = :parent_key` с условием сущности (`getCondition()`) →
 * те же ключи наверх. Удаляются все строки ребёнка у этого владельца; ребёнка нет — запрос ничего не удалит, это не
 * ошибка. Связи у операции нет или она без `replace` (ребёнок назван `{type, id}`: оставить или изменить) — только
 * `input`, запроса нет.
 *
 * Собственных детей удалённого ребёнка удаляет `ON DELETE CASCADE` базы. Можно ли удалять ресурс ребёнка (`DELETE` в
 * `getMethods()`), проверил парсер по форме документа.
 *
 * Ребёнка, чей ресурс удаляет себя сам (`Resource\DeleteInterface`), своим запросом удалять нельзя — метод
 * `delete()` остался бы в стороне. Для такой связи план ставит наследника `EntityManualReplaceWriter` (узел
 * `EntityManualReplaceNode`): условие поиска то же, но ребёнок выбирается и удаляется методом ресурса.
 *
 * Условие «кроме названных» (`<pk> NOT IN (…)`) в `addConditions()` осталось от времени, когда исполнитель выполнял
 * и полную замену списка: у связи «к одному» при `replace` названных детей не бывает, и оно всегда пусто.
 *
 * Не путать с `EntityReplaceJoinWriter` — исполнителем всей связи «один ко многим» (чтение детей владельца, сверка
 * списка, удаление неназванных, передача детей): этот только удаляет ребёнка связи «к одному» и сам детей не
 * передаёт.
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
     * Удаляет текущего ребёнка владельца: один `DELETE` по главной таблице ребёнка. Наследник
     * `EntityManualReplaceWriter` удаляет его методом ресурса.
     *
     * @param class-string<DatabaseEntitySource> $entity главная таблица ребёнка
     * @param list<int>                          $listed id названных детей; у связи «к одному» при замене всегда пусто
     */
    protected function remove(string $entity, int $parent_key, array $listed): void
    {
        $delete = new Delete(new UpdateOrDeleteTarget(new QualifiedName(...$entity::TABLE)));
        $parameters = $this->addConditions(statement: $delete, entity: $entity, parent_key: $parent_key, listed: $listed);
        StatementRunner::run(pdo: $this->pdo, statement: $delete, parameters: $parameters);
    }

    /**
     * Условие «ребёнок этого владельца» в `WHERE` запроса: `<relation[1]> = :parent_key` и условие сущности
     * (`getCondition()`); если названные есть — ещё `<pk> NOT IN (названные)` (у связи «к одному» при замене их нет).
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
