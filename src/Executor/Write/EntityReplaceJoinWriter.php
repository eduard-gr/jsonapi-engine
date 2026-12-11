<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use sad_spirit\pg_builder\Delete;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\expressions\InExpression;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\ExpressionList;
use sad_spirit\pg_builder\nodes\range\UpdateOrDeleteTarget;

/**
 * Связь по владению «один ко многим», детей которой удаляет библиотека (у ресурса детей есть `DELETE`, своего
 * метода `delete()` нет). Наследник `AbstractEntityReplaceJoinWriter`: поток, проверка списка и обход детей — как у
 * предка; свой шаг — детей владельца, которых клиент не назвал, узел удаляет сам, одним запросом. Строит
 * `WriterBuilder` по `EntityReplaceJoinNode`.
 *
 * Шаг замены:
 *  - названных детей в списке нет (пустой список или только новые дети) — клиент не оставил ни одного существующего
 *    ребёнка, удаляются все: `DELETE FROM <главная таблица ребёнка> WHERE <relation[1]> = :parent_key`. Проверять
 *    некого, поэтому детей владельца узел не читает — запрос один;
 *  - названные есть — дети владельца читаются (`getOwnedChildIds()`), названные сверяются (`throwIfNotOwned()`),
 *    неназванные удаляются одним `DELETE … WHERE <relation[1]> = :parent_key AND <pk> IN (неназванные)`. Клиент
 *    назвал всех — запроса `DELETE` нет.
 *
 * Удаляется строка главной таблицы ребёнка с условием сущности (`getCondition()`); его собственных детей удаляет
 * `ON DELETE CASCADE` базы. В место ребёнка удаление не уходит: ветви `remove` у него нет.
 *
 * Условие удаления — `IN (неназванные)`, а не `NOT IN (названные)`: удаляются ровно те строки, которые узел прочитал
 * и заблокировал (у сущности с `RowLock::None` — только прочитал); ребёнок, добавленный другим запросом после чтения, останется. Удаление всех детей — исключение:
 * там условие только по владельцу, и такой ребёнок тоже удалится.
 */
final readonly class EntityReplaceJoinWriter extends AbstractEntityReplaceJoinWriter
{
    #[\Override]
    protected function replace(int $parent_key, array $listed, array $link): void
    {
        if ($listed === []) {
            $this->remove(parent_key: $parent_key);

            return;
        }
        $owned = $this->getOwnedChildIds(parent_key: $parent_key);
        $this->throwIfNotOwned(listed: $listed, owned: $owned);
        $this->remove(parent_key: $parent_key, unlisted: array_values(array_diff($owned, $listed)));
    }

    /**
     * Удаляет детей владельца одним `DELETE`. Два режима по второму аргументу:
     *  - список не передан (`null`) — удаляются ВСЕ дети владельца;
     *  - список передан — удаляются только названные в нём; пустой список — запроса нет.
     * Пустой список и непереданный — разные случаи: «удалять некого» и «удалить всех».
     *
     * @param list<int>|null $unlisted id детей владельца, которых нет в списке клиента; `null` — все дети владельца
     */
    private function remove(int $parent_key, ?array $unlisted = null): void
    {
        if ($unlisted === []) {
            return;
        }
        $entity = $this->getEntity();
        $delete = new Delete(new UpdateOrDeleteTarget(new QualifiedName(...$entity::TABLE)));
        // Колонка связи остаётся в условии и рядом со списком id: строка другого владельца не удалится ни при каких id
        $delete->where->and(new OperatorExpression(
            '=',
            new ColumnReference($entity::getColumn($this->relation[1])),
            new NamedParameter('parent_key'),
        ));
        $condition = $entity::getCondition();
        if ($condition !== null) {
            $delete->where->and($condition);
        }
        $parameters = ['parent_key' => $parent_key];
        if ($unlisted !== null) {
            $delete->where->and(new InExpression(
                new ColumnReference($entity::getColumn($this->resource::getPrimaryKeyColumnName())),
                new ExpressionList(array_map(
                    static fn(int $position): NamedParameter => new NamedParameter("unlisted_{$position}"),
                    array_keys($unlisted),
                )),
            ));
            foreach ($unlisted as $position => $id) {
                $parameters["unlisted_{$position}"] = $id;
            }
        }
        StatementRunner::run(pdo: $this->pdo, statement: $delete, parameters: $parameters);
    }
}
