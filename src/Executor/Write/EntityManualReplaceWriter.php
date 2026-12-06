<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use LogicException;
use PDO;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\OrderByElement;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\TargetElement;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\range\RelationReference;

/**
 * Полная замена связи по владению, дети которой удаляют себя сами (`Resource\DeleteInterface`). Наследник
 * `EntityReplaceWriter`: когда выполнять замену, кто названные дети и условие «неназванные дети владельца» — как у
 * родителя; отличается только само удаление. Строит `WriterBuilder` по `EntityManualReplaceNode`.
 *
 * Поток удаления: `SELECT <pk> FROM <главная таблица ребёнка> WHERE <relation[1]> = :parent AND <pk> NOT IN
 * (названные) ORDER BY <pk>` → на каждый id `$resource->delete(DeleteOperation(id), [relation[1] => ключ владельца])`
 * — тот же вызов, что у `ManualDeleteResourceWriter` для элемента с `meta.op: remove`. Запрос только читает: всё
 * удаление — дело метода ресурса (UseCase приложения).
 *
 * Пустые ключи от метода здесь не ошибка: ребёнка уже нет (метод считает его удалённым, например при «мягком»
 * удалении, когда строка остаётся в таблице) — он пропускается. Непустые ключи без первичного ключа —
 * `LogicException`. Чтобы «мягко» удалённые строки не выбирались каждый раз заново, сущность ребёнка должна их
 * скрывать (представление или условие сущности `getCondition()`).
 *
 * Ограничения: неназванных детей находит SQL, поэтому главная таблица ребёнка — сущность (`DatabaseEntitySource`) с
 * колонкой связи; ребёнка над чужим источником план не допускает. Запросов — один `SELECT` и по вызову метода на
 * ребёнка. Ресурс без `DELETE` в `getMethods()` — `LogicException` в конструкторе.
 */
final readonly class EntityManualReplaceWriter extends EntityReplaceWriter
{
    /**
     * @param array{0: string, 1: string} $relation [колонка владельца, колонка ребёнка]
     * @param AbstractResource&DeleteInterface    $resource ресурс ребёнка: экземпляр из контейнера зависимостей
     */
    public function __construct(
        PDO $pdo,
        string $name,
        array $relation,
        private AbstractResource&DeleteInterface $resource,
        PushExecutorInterface $input,
    ) {
        if (!$resource::isMethodAllowed(AbstractResource::DELETE)) {
            throw new LogicException($resource::class . ' does not allow DELETE');
        }
        parent::__construct(
            pdo: $pdo,
            name: $name,
            relation: $relation,
            child_resource: $resource::class,
            input: $input,
        );
    }

    #[\Override]
    protected function remove(string $entity, int $parent_key, array $listed): void
    {
        $primary = $this->child_resource::getPrimaryKeyColumnName();
        $select = new Select(new TargetList([new TargetElement(new ColumnReference($entity::getColumn($primary)))]));
        $select->from[] = new RelationReference(new QualifiedName(...$entity::TABLE));
        $parameters = $this->addConditions(statement: $select, entity: $entity, parent_key: $parent_key, listed: $listed);
        // Порядок удаления детей — по первичному ключу: один и тот же при каждом выполнении
        $select->order[] = new OrderByElement(new ColumnReference($entity::getColumn($primary)));

        $link = [$this->relation[1] => $parent_key];
        foreach (StatementRunner::run(pdo: $this->pdo, statement: $select, parameters: $parameters) as $row) {
            $keys = $this->resource->delete(
                operation: new DeleteOperation(
                    resource: $this->child_resource,
                    identity: new PersistentIdentity(
                        id: (int) $row[$entity::getColumn($primary)],
                    ),
                ),
                link: $link,
            );
            if ($keys !== [] && !isset($keys[$primary])) {
                throw new LogicException($this->resource::class . "::delete() must return the primary key {$primary} or nothing");
            }
        }
    }
}
