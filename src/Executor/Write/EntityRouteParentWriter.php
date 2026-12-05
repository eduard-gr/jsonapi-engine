<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Route\RouteLink;
use LogicException;
use PDO;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\enums\LockingStrength;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\LockingElement;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\TargetElement;
use sad_spirit\pg_builder\nodes\expressions\InExpression;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\range\RelationReference;

/**
 * Родитель из пути вложенного маршрута (`POST /certificates/1/domains`): проверка, что он есть под всеми своими
 * предками, и колонки связи для корней. Строит `WriterBuilder::getRoot()` по `EntityRouteParentNode`.
 *
 * Поток: звенья пути → `SELECT <pk> FROM <главная таблица родителя> WHERE <pk> = :id` [`FOR KEY SHARE`] → нет —
 * `WriteNotFoundException` (404); есть — `[колонка связи ребёнка => id родителя]`.
 *
 * Предки родителя (путь длиннее одного звена) проверяются тем же запросом — вложенным условием на колонку связи:
 * `… AND <колонка связи с предком> IN (SELECT <pk> FROM <главная таблица предка> WHERE <pk> = :id_1 AND …)`.
 * Какое звено не сошлось, запрос не говорит: ошибка называет родителя — под этим путём его нет.
 *
 * Проверка идёт через главные таблицы моделей: если это view или таблица под RLS, невидимый пользователю родитель —
 * тоже 404, а не вставка к чужому (внешний ключ базы RLS не видит). `lock` = `FOR KEY SHARE` (PostgreSQL) на строке
 * родителя: её не удалят между проверкой и вставкой; ту же блокировку берёт сам внешний ключ при вставке. Строки
 * дальних предков не блокируются. SQLite такой конструкции не знает — `lock` выключается параметром.
 *
 * Тем же запросом позже лягут проверки целей связей по внешнему ключу (пока не делаются: несуществующая цель —
 * нарушение внешнего ключа базы, `WriteConstraintException`, 404).
 */
final readonly class EntityRouteParentWriter
{
    /**
     * @param non-empty-list<RouteLink> $links предки от ближайшего: первый — родитель
     * @param bool                      $lock  блокировать строку родителя (`FOR KEY SHARE`)
     */
    public function __construct(
        private PDO $pdo,
        private array $links,
        private bool $lock,
    ) {}

    /**
     * @return array<string, int>
     * @throws WriteNotFoundException
     */
    public function link(): array
    {
        // От дальнего предка к родителю: запрос каждого звена — условие в запросе следующего
        $select = null;
        $parameters = [];
        foreach (array_reverse($this->links, true) as $position => $link) {
            $entity = ModelTree::of($link->resource)->getRootEntity()
                ?? throw new LogicException("{$link->resource}: invalid model");
            $primary = $entity::getPrimaryKeyColumnName();
            $name = $position === 0 ? 'id' : "id_{$position}";
            $parameters[$name] = $link->id;

            $ancestor = $select;
            $select = new Select(new TargetList([new TargetElement(new ColumnReference($entity::getColumn($primary)))]));
            $select->from[] = new RelationReference(new QualifiedName(...$entity::TABLE));
            $select->where->and(new OperatorExpression(
                '=',
                new ColumnReference($entity::getColumn($primary)),
                new NamedParameter($name),
            ));
            // Постоянные колонки сущности (`FIXED`): строка другого вида из той же таблицы не найдётся
            foreach (ModelTree::getFixedValueExpressions(entity: $entity) as $condition) {
                $select->where->and($condition);
            }
            // Предок этого звена: колонка связи с ним — в этой же таблице (проверил планировщик)
            if ($ancestor !== null) {
                $select->where->and(new InExpression(
                    new ColumnReference($entity::getColumn($this->links[$position + 1]->column)),
                    $ancestor,
                ));
            }
        }
        if ($this->lock) {
            $select->locking[] = new LockingElement(LockingStrength::KEY_SHARE);
        }

        $parent = $this->links[0];
        if (StatementRunner::run(pdo: $this->pdo, statement: $select, parameters: $parameters) === []) {
            throw new WriteNotFoundException(
                type: $parent->resource::getType(),
                id: $parent->id,
                detail: "{$parent->resource::getType()} {$parent->id} not found",
            );
        }

        return [$parent->column => $parent->id];
    }

    /**
     * @return array<string, mixed>
     */
    public function explain(): array
    {
        $parent = $this->links[0];

        return [
            'node' => static::class,
            'parent' => $parent->resource,
            'relation' => [$parent->key, $parent->column],
            'id' => $parent->id,
            'lock' => $this->lock,
            'ancestors' => array_map(
                static fn(RouteLink $link): array => ['parent' => $link->resource, 'relation' => [$link->key, $link->column], 'id' => $link->id],
                \array_slice($this->links, 1),
            ),
        ];
    }
}
