<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\AbstractResource;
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
 * Родитель из пути вложенного маршрута (`POST /certificates/{certificate_id}/domains`): проверка, что он есть под
 * всеми своими предками, и колонки связи для корней. Строит `WriterBuilder::getRoot()` по `EntityRouteParentNode` и
 * значениям аргументов маршрута.
 *
 * Поток: id из адреса → `SELECT <pk> FROM <главная таблица родителя> WHERE <pk> = :id` [`FOR KEY SHARE`] → нет —
 * `WriteNotFoundException` (404); есть — `[relation[1] => id]`.
 *
 * Предки родителя (`ancestor`, путь длиннее одного звена) проверяются тем же запросом — вложенным условием на колонку
 * связи: `… AND <колонка связи с предком> IN (SELECT <pk> FROM <главная таблица предка> WHERE <pk> = :id_1 AND …)`.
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
     * @param class-string<AbstractResource> $parent
     * @param array{0: string, 1: string}    $relation [первичный ключ родителя, колонка связи ребёнка]
     * @param int                            $id       id родителя из адреса
     * @param bool                           $lock     блокировать строку родителя (`FOR KEY SHARE`)
     * @param self|null                      $ancestor предок родителя по пути со своим id; его `lock` не используется
     */
    public function __construct(
        private PDO $pdo,
        private string $parent,
        private array $relation,
        private int $id,
        private bool $lock,
        private ?self $ancestor = null,
    ) {}

    /**
     * @return array<string, int>
     * @throws WriteNotFoundException
     */
    public function link(): array
    {
        $parameters = [];
        $select = $this->getSelect(parameters: $parameters);
        if ($this->lock) {
            $select->locking[] = new LockingElement(LockingStrength::KEY_SHARE);
        }
        if (StatementRunner::run(pdo: $this->pdo, statement: $select, parameters: $parameters) === []) {
            throw new WriteNotFoundException(
                type: $this->parent::getType(),
                id: $this->id,
                detail: "{$this->parent::getType()} {$this->id} not found",
            );
        }

        return [$this->relation[1] => $this->id];
    }

    /**
     * Запрос строки этого ресурса по id; его предок — вложенным условием на колонку связи с ним.
     *
     * @param array<string, int> $parameters по ссылке: параметры запроса, сюда добавляется id (`id`, у предков —
     *                                       `id_1`, `id_2`…)
     */
    private function getSelect(array &$parameters): Select
    {
        $entity = ModelTree::of($this->parent)->getRootEntity()
            ?? throw new LogicException("{$this->parent}: invalid model");
        $primary = $entity::getPrimaryKeyColumnName();
        $name = $parameters === [] ? 'id' : 'id_' . \count($parameters);
        $parameters[$name] = $this->id;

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
        // Предок: колонка связи с ним — в этой же таблице (проверил планировщик)
        if ($this->ancestor !== null) {
            $select->where->and(new InExpression(
                new ColumnReference($entity::getColumn($this->ancestor->relation[1])),
                $this->ancestor->getSelect(parameters: $parameters),
            ));
        }

        return $select;
    }

    /**
     * @return array<string, mixed>
     */
    public function explain(): array
    {
        return [
            'node' => static::class,
            'parent' => $this->parent,
            'relation' => $this->relation,
            'id' => $this->id,
            'lock' => $this->lock,
            ...($this->ancestor === null ? [] : ['ancestor' => $this->ancestor->explain()]),
        ];
    }
}
