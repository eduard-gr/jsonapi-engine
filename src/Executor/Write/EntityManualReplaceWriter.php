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
 * Замена ребёнка связи по владению «к одному», когда ребёнок удаляет себя сам (`Resource\DeleteInterface`):
 * удаляет текущего ребёнка владельца методом `delete()` ресурса. Наследник `EntityReplaceWriter`: когда выполнять
 * замену и условие поиска ребёнка — как у родителя; отличается только само удаление. Строит `WriterBuilder` по
 * `EntityManualReplaceNode`.
 *
 * Поток удаления: `SELECT <pk> FROM <главная таблица ребёнка> WHERE <relation[1]> = :parent_key ORDER BY <pk>` →
 * на каждый найденный id `$resource->delete(DeleteOperation(id), [relation[1] => ключ владельца])` — тот же вызов,
 * что у `ManualDeleteResourceWriter` при `DELETE /…/{id}`. Запрос только читает: всё удаление — дело метода ресурса
 * (UseCase приложения).
 *
 * Пустые ключи от метода здесь не ошибка: ребёнка уже нет (метод считает его удалённым) — он пропускается. Непустые
 * ключи без первичного ключа — `LogicException`. У связи «один ко многим» (`EntityManualReplaceJoinWriter`) правило
 * другое: там пустые ключи — 404, потому что удаление идёт через место детей.
 *
 * Ограничения: ребёнка находит SQL, поэтому его главная таблица — сущность (`DatabaseEntitySource`) с колонкой
 * связи; ребёнка над чужим источником план не допускает. Запросов — один `SELECT` и по вызову метода на найденную
 * строку. Ресурс без `DELETE` в `getMethods()` — `LogicException` в конструкторе.
 *
 * Не путать с `EntityManualReplaceJoinWriter` — исполнителем всей связи «один ко многим»: этот только удаляет
 * ребёнка связи «к одному».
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
