<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Delete\DeleteEntityWriter;
use Ggs\JsonApiEngine\Executor\Delete\ManualDeleteResourceWriter;
use Ggs\JsonApiEngine\Executor\Insert\InsertOptionalEntityWriter;
use Ggs\JsonApiEngine\Executor\Insert\InsertResourceWriter;
use Ggs\JsonApiEngine\Executor\Insert\ManualInsertResourceWriter;
use Ggs\JsonApiEngine\Executor\Insert\InsertEntityJoinWriter;
use Ggs\JsonApiEngine\Executor\Insert\InsertEntityWriter;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Executor\EntityWriterInterface;
use Ggs\JsonApiEngine\Executor\Update\ManualUpdateResourceWriter;
use Ggs\JsonApiEngine\Executor\Update\UpdateOptionalEntityWriter;
use Ggs\JsonApiEngine\Executor\Update\UpdateResourceWriter;
use Ggs\JsonApiEngine\Executor\Update\UpdateEntityJoinWriter;
use Ggs\JsonApiEngine\Executor\Update\UpdateEntityWriter;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Select\RouteArgument;
use Ggs\JsonApiEngine\Plan\Write\EntityRouteParentNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertOptionalEntityNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertEntityJoinNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertEntityNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateOptionalEntityNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateEntityJoinNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateEntityNode;
use Ggs\JsonApiEngine\Executor\Delete\DeleteForeignDataWriter;
use Ggs\JsonApiEngine\Executor\Insert\InsertForeignDataWriter;
use Ggs\JsonApiEngine\Executor\Update\UpdateForeignDataWriter;
use Ggs\JsonApiEngine\Model\DeleteForeignDataInterface;
use Ggs\JsonApiEngine\Model\ForeignDataSource;
use Ggs\JsonApiEngine\Model\InsertForeignDataInterface;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Model\RowLock;
use Ggs\JsonApiEngine\Model\UpdateForeignDataInterface;
use Ggs\JsonApiEngine\Plan\Delete\DeleteEntityNode;
use Ggs\JsonApiEngine\Plan\Delete\DeleteForeignDataNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertForeignDataNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateForeignDataNode;
use Ggs\JsonApiEngine\Plan\Write\KeepForeignDataNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\KeepEntityNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteLinkedKeyNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceNode;
use Ggs\JsonApiEngine\Plan\Write\EntityReplaceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use LogicException;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Собирает по плану записи (`Plan\Write\WritePlanner`) дерево исполнителей (`…Writer`). Пара к ReaderBuilder: тот
 * строит читателей по плану SELECT.
 *
 * Поток: неизменяемое дерево плана → `WriteRootWriter` (`getRoot()`) над деревом `PushExecutorInterface` на одно выполнение (план
 * переиспользуемый). Чего нет в плане, даёт вызывающий: корни дерева операций и id родителя из вложенного маршрута.
 *
 * Узел плана и исполнитель соответствуют по основе имени: `WriteRootNode` → `WriteRootWriter`, `EntityRouteParentNode` →
 * `EntityRouteParentWriter` (с id из аргументов маршрута; предки родителя — вложенные `EntityRouteParentWriter`), `WriteJoinNode` → `WriteJoinWriter`, `EntityReplaceNode` →
 * `EntityReplaceWriter` (его наследник `EntityManualReplaceNode` → `EntityManualReplaceWriter` с объектом ресурса
 * ребёнка из контейнера), `WriteOperationNode` → `WriteOperationWriter`; ветви места — `InsertResourceNode` →
 * `InsertResourceWriter`, `ManualInsertResourceNode` → `ManualInsertResourceWriter`, `UpdateResourceNode` →
 * `UpdateResourceWriter`, `ManualUpdateResourceNode` → `ManualUpdateResourceWriter`, `ManualDeleteResourceNode` →
 * `ManualDeleteResourceWriter`, `KeepEntityNode` →
 * `KeepEntityWriter`, `WriteLinkedKeyNode` (сторож над ветвью) → `WriteLinkedKeyWriter`, `DeleteEntityNode` →
 * `DeleteEntityWriter`; уровень таблиц — `InsertEntityJoinNode` → `InsertEntityJoinWriter`,
 * `InsertOptionalEntityNode` → `InsertOptionalEntityWriter`, `InsertEntityNode` → `InsertEntityWriter`
 * (`getInsertEntities()`), `UpdateEntityJoinNode` → `UpdateEntityJoinWriter`, `UpdateOptionalEntityNode` →
 * `UpdateOptionalEntityWriter`, `UpdateEntityNode` → `UpdateEntityWriter` (`getUpdateEntities()`).
 *
 * Сам сборщик состояния выполнения не хранит; исполнители, которые выполняют SQL, получают его PDO, проверки
 * существования — флаг `lock`.
 *
 * Блокировка: какую блокировку брать на строку таблицы, объявляет её сущность — `#[Entity(lock: …)]`, по умолчанию
 * `FOR KEY SHARE` (`Model\RowLock`). `SELECT … FOR KEY SHARE` в PostgreSQL требует у роли права `UPDATE` на таблицу;
 * сущность таблицы, на которую его нет, объявляет `RowLock::None`, и родитель вложенного маршрута над ней
 * проверяется обычным `SELECT` (есть ли он и виден ли). Без блокировки родителя могут удалить между проверкой и
 * вставкой — тогда вставку остановит внешний ключ базы (`WriteConstraintException`, 404), если он есть. Флаг `lock`
 * сборщика — общий выключатель: false — база блокировок строк не знает (SQLite), объявления сущностей не действуют.
 *
 * Контейнер зависимостей (PSR-11) — источник объектов клиентских классов, как у `ReaderBuilder`: объект по имени
 * класса даёт сборщик, создаёт его контейнер приложения. Так сборщик берёт ресурсы: в плане ресурс — имя класса,
 * а `InsertResourceWriter` и `UpdateResourceWriter` (они превращают данные операции в строку) получают объект
 * `container->get(класс ресурса)` — всегда, и у ресурса без зависимостей тоже. Им же сборщик даёт десериализатор
 * (строка из данных операции): `ResourceDeserializer` — по описанию ресурса, а для ресурса, реализующего
 * `Resource\DeserializeInterface`, — `ManualResourceDeserializer` (метод `deserialize()` ресурса); выбор — по классу
 * ресурса из плана. Исполнители своей записи ресурса — `ManualInsertResourceWriter`, `ManualUpdateResourceWriter`,
 * `ManualDeleteResourceWriter` — тоже получают объект ресурса из контейнера (они вызывают его `insert()`,
 * `update()`, `delete()`), десериализатора и поддерева таблиц у них нет; какой узел стоит в ветви, решил
 * `WritePlanner`, а объект без нужного интерфейса — LogicException при сборке.
 * Ресурса нет в контейнере —
 * исключение контейнера; контейнер отдал объект другого класса — LogicException; обе — при сборке. Остальным
 * исполнителям хватает имени класса: они читают только описание.
 *
 * Чужие источники (`Model\ForeignDataSource`): узлы `InsertForeignDataNode`, `UpdateForeignDataNode` (входы узлов
 * ресурса), `KeepForeignDataNode`, `DeleteForeignDataNode` отображаются в `InsertForeignDataWriter`,
 * `UpdateForeignDataWriter`, `KeepForeignDataWriter`, `DeleteForeignDataWriter`. Объект источника сборщик берёт из
 * контейнера по классу из плана; аргументы маршрута (`$arguments` у `getRoot()` и `build()`) — значения одного
 * выполнения, в плане их нет — передаёт каждому такому исполнителю как есть. Вид источника сборщик не выясняет:
 * это сделал `WritePlanner`.
 *
 * Те же `$arguments` несут значения аргументов пути вложенного маршрута (`WritePlanner::plan()` с `path`): id каждого
 * предка — проверке родителя (`EntityRouteParentWriter`), id самого ресурса, если путь его называет, — на сверку с
 * корневой операцией. Значения нет или оно не целое — LogicException при сборке; лишние ключи не ошибка (их читают
 * чужие источники).
 */
final readonly class WriterBuilder
{
    /**
     * @param bool $lock блокировка строк в проверках существования (PostgreSQL): true — как объявила сущность
     *                   (`#[Entity(lock: …)]`, по умолчанию `FOR KEY SHARE`); false — блокировки нет нигде (SQLite)
     */
    public function __construct(
        private PDO $pdo,
        private bool $lock,
        private ContainerInterface $container,
    ) {}

    /**
     * Корень записи. Значения, которых нет в плане, даёт вызывающий: корни дерева операций и аргументы маршрута.
     *
     * @param list<WriteOperation> $data      корни дерева операций
     * @param array<string, mixed> $arguments аргументы маршрута: значения аргументов пути (id предков — обязательны,
     *                                        целые; `WritePlanner::plan()` с `path`) и всё, что нужно чужим
     *                                        источникам, — те получают массив как есть
     * @throws LogicException если значения аргумента пути нет, оно не целое или id ресурса из аргументов не
     *                        совпадает с id корневой операции
     */
    public function getRoot(WriteRootNode $plan, array $data, array $arguments = []): WriteRootWriter
    {
        // Путь назвал аргумент самого ресурса: id лежит в операции (его проверил парсер), аргумент обязан совпасть
        if ($plan->argument !== null) {
            $id = new RouteArgument(name: $plan->argument)->getValue(arguments: $arguments);
            foreach ($data as $operation) {
                if ((!$operation instanceof UpdateOperation && !$operation instanceof DeleteOperation) || $operation->identity->id !== $id) {
                    throw new LogicException(
                        "Route argument {$plan->argument} = {$id} is the id of the resource: every root operation must update or delete this resource",
                    );
                }
            }
        }

        return new WriteRootWriter(
            root: $this->build(plan: $plan->input, arguments: $arguments),
            data: $data,
            route: $plan->route === null ? null : $this->getRouteParent(plan: $plan->route, arguments: $arguments),
        );
    }

    /**
     * Проверка родителя маршрута со всеми его предками; значения id — из аргументов.
     *
     * @param array<string, mixed> $arguments аргументы маршрута
     * @throws LogicException если значения аргумента нет или оно не целое
     */
    private function getRouteParent(EntityRouteParentNode $plan, array $arguments): EntityRouteParentWriter
    {
        return new EntityRouteParentWriter(
            pdo: $this->pdo,
            parent: $plan->parent,
            relation: $plan->relation,
            id: new RouteArgument(name: $plan->argument)->getValue(arguments: $arguments),
            lock: $this->isLocked(resource: $plan->parent),
            ancestor: $plan->ancestor === null ? null : $this->getRouteParent(plan: $plan->ancestor, arguments: $arguments),
        );
    }

    /**
     * Блокируется ли строка ресурса при проверке существования: блокировка включена у сборщика и сущность главной
     * таблицы его модели от неё не отказалась (`#[Entity(lock: RowLock::None)]`).
     *
     * @param class-string<AbstractResource> $resource
     */
    private function isLocked(string $resource): bool
    {
        if (!$this->lock) {
            return false;
        }
        $entity = ModelTree::of($resource)->getRootEntity();

        return $entity !== null && $entity::getLock() === RowLock::KeyShare;
    }

    /**
     * Дерево уровня ресурсов: связи, замены и развилки мест.
     *
     * @param array<string, mixed> $arguments аргументы маршрута для чужих источников
     */
    public function build(WriteJoinNode|EntityReplaceNode|WriteOperationNode $plan, array $arguments = []): PushExecutorInterface
    {
        if ($plan instanceof WriteJoinNode) {
            return new WriteJoinWriter(
                name: $plan->name,
                relation: $plan->relation,
                parent: $this->build(plan: $plan->parent, arguments: $arguments),
                child: $this->build(plan: $plan->child, arguments: $arguments),
            );
        }
        // Наследник раньше родителя: `EntityManualReplaceNode` — тоже `EntityReplaceNode`
        if ($plan instanceof EntityManualReplaceNode) {
            $resource = $this->getResource(resource: $plan->child_resource);
            if (!$resource instanceof DeleteInterface) {
                throw new LogicException("{$plan->child_resource} does not implement " . DeleteInterface::class);
            }

            return new EntityManualReplaceWriter(
                pdo: $this->pdo,
                name: $plan->name,
                relation: $plan->relation,
                resource: $resource,
                input: $this->build(plan: $plan->input, arguments: $arguments),
            );
        }
        if ($plan instanceof EntityReplaceNode) {
            return new EntityReplaceWriter(
                pdo: $this->pdo,
                name: $plan->name,
                relation: $plan->relation,
                child_resource: $plan->child_resource,
                input: $this->build(plan: $plan->input, arguments: $arguments),
            );
        }

        return new WriteOperationWriter(
            resource: $plan->resource,
            add: $plan->add === null ? null : $this->getInsertWriter(plan: $plan->add, arguments: $arguments),
            update: $plan->update === null ? null : $this->getBranchWriter(plan: $plan->update, arguments: $arguments),
            keep: $plan->keep === null ? null : $this->getBranchWriter(plan: $plan->keep, arguments: $arguments),
            remove: $plan->remove === null ? null : $this->getBranchWriter(plan: $plan->remove, arguments: $arguments),
        );
    }

    /**
     * Исполнитель ветви `add` места: вставка методом ресурса (`ManualInsertResourceNode` — лист) или запись движка
     * (`InsertResourceNode` — строка из операции и поддерево таблиц или чужой источник).
     *
     * @param array<string, mixed> $arguments аргументы маршрута для чужих источников
     * @throws LogicException если ресурс узла `ManualInsertResourceNode` не реализует `Resource\InsertInterface`
     */
    private function getInsertWriter(InsertResourceNode|ManualInsertResourceNode $plan, array $arguments): PushExecutorInterface
    {
        if ($plan instanceof ManualInsertResourceNode) {
            $resource = $this->getResource(resource: $plan->resource);
            if (!$resource instanceof InsertInterface) {
                throw new LogicException("{$plan->resource} does not implement " . InsertInterface::class);
            }

            return new ManualInsertResourceWriter(
                resource: $resource,
            );
        }

        return new InsertResourceWriter(
            resource: $this->getResource(resource: $plan->resource),
            deserializer: $this->getDeserializer(resource: $plan->resource),
            input: $plan->input instanceof InsertForeignDataNode
                ? new InsertForeignDataWriter(
                    source: $this->getForeignDataSource(source: $plan->input->source, capability: InsertForeignDataInterface::class),
                    arguments: $arguments,
                )
                : $this->getInsertEntities(plan: $plan->input),
        );
    }

    /**
     * Исполнитель ветви места, у которой есть id ресурса: изменение, поиск, удаление — или сторож над ней.
     * Узел сущности — исполнитель с SQL, узел чужого источника — исполнитель, который вызывает метод источника,
     * узел своей записи ресурса (`Manual…ResourceNode`) — исполнитель, который вызывает метод ресурса.
     *
     * @param array<string, mixed> $arguments аргументы маршрута для чужих источников
     */
    private function getBranchWriter(
        UpdateResourceNode|ManualUpdateResourceNode|KeepEntityNode|KeepForeignDataNode|DeleteEntityNode|DeleteForeignDataNode|ManualDeleteResourceNode|WriteLinkedKeyNode $plan,
        array $arguments,
    ): PushExecutorInterface {
        if ($plan instanceof WriteLinkedKeyNode) {
            return new WriteLinkedKeyWriter(
                key: $plan->key,
                input: $this->getBranchWriter(plan: $plan->input, arguments: $arguments),
            );
        }
        if ($plan instanceof ManualUpdateResourceNode) {
            $resource = $this->getResource(resource: $plan->resource);
            if (!$resource instanceof UpdateInterface) {
                throw new LogicException("{$plan->resource} does not implement " . UpdateInterface::class);
            }

            return new ManualUpdateResourceWriter(
                resource: $resource,
            );
        }
        if ($plan instanceof ManualDeleteResourceNode) {
            $resource = $this->getResource(resource: $plan->resource);
            if (!$resource instanceof DeleteInterface) {
                throw new LogicException("{$plan->resource} does not implement " . DeleteInterface::class);
            }

            return new ManualDeleteResourceWriter(
                resource: $resource,
            );
        }
        if ($plan instanceof UpdateResourceNode) {
            return new UpdateResourceWriter(
                resource: $this->getResource(resource: $plan->resource),
                deserializer: $this->getDeserializer(resource: $plan->resource),
                input: $plan->input instanceof UpdateForeignDataNode
                    ? new UpdateForeignDataWriter(
                        source: $this->getForeignDataSource(source: $plan->input->source, capability: UpdateForeignDataInterface::class),
                        arguments: $arguments,
                    )
                    : $this->getUpdateEntities(plan: $plan->input),
            );
        }
        if ($plan instanceof KeepForeignDataNode) {
            return new KeepForeignDataWriter(
                resource: $plan->resource,
                source: $this->getForeignDataSource(source: $plan->source, capability: UpdateForeignDataInterface::class),
                arguments: $arguments,
            );
        }
        if ($plan instanceof DeleteForeignDataNode) {
            return new DeleteForeignDataWriter(
                resource: $plan->resource,
                source: $this->getForeignDataSource(source: $plan->source, capability: DeleteForeignDataInterface::class),
                arguments: $arguments,
            );
        }
        if ($plan instanceof KeepEntityNode) {
            return new KeepEntityWriter(
                pdo: $this->pdo,
                resource: $plan->resource,
            );
        }

        return new DeleteEntityWriter(
            pdo: $this->pdo,
            resource: $plan->resource,
        );
    }

    /**
     * Объект ресурса из контейнера зависимостей.
     *
     * @param class-string<AbstractResource> $resource
     * @throws LogicException если контейнер отдал не этот ресурс
     */
    private function getResource(string $resource): AbstractResource
    {
        $object = $this->container->get($resource);
        if (!$object instanceof $resource) {
            throw new LogicException("Container returned " . get_debug_type($object) . " for resource {$resource}");
        }

        return $object;
    }

    /**
     * Объект чужого источника из контейнера зависимостей.
     *
     * @template TCapability of object
     * @param class-string<ForeignDataSource>     $source     класс источника из плана
     * @param class-string<TCapability>           $capability интерфейс операции
     * @return ForeignDataSource&TCapability
     * @throws LogicException если контейнер отдал не этот источник
     */
    private function getForeignDataSource(string $source, string $capability): ForeignDataSource
    {
        $object = $this->container->get($source);
        if (!$object instanceof $source || !$object instanceof $capability) {
            throw new LogicException('Container returned ' . get_debug_type($object) . " for data source {$source}");
        }

        return $object;
    }

    /**
     * Чем писатель ресурса строит строку из операции: ресурс реализует `DeserializeInterface` — его методом
     * `deserialize()` (`ManualResourceDeserializer`), иначе по описанию (`ResourceDeserializer`).
     *
     * @param class-string<AbstractResource> $resource
     */
    private function getDeserializer(string $resource): ResourceDeserializer
    {
        if (is_a($resource, DeserializeInterface::class, true)) {
            return new ManualResourceDeserializer(
                resource: $this->getResource(resource: $resource),
            );
        }

        return new ResourceDeserializer(
            resource: $this->getResource(resource: $resource),
        );
    }

    /**
     * Поддерево таблиц вставки по плану `InsertPlanner::getEntities()`.
     */
    public function getInsertEntities(InsertEntityJoinNode|InsertEntityNode|InsertOptionalEntityNode $plan): EntityWriterInterface
    {
        if ($plan instanceof InsertEntityJoinNode) {
            return new InsertEntityJoinWriter(
                relation: $plan->relation,
                parent: $this->getInsertEntities(plan: $plan->parent),
                child: $this->getInsertEntities(plan: $plan->child),
            );
        }
        if ($plan instanceof InsertOptionalEntityNode) {
            return new InsertOptionalEntityWriter(
                input: $this->getInsertEntities(plan: $plan->input),
            );
        }

        return new InsertEntityWriter(
            pdo: $this->pdo,
            entity: $plan->entity,
            columns: $plan->columns,
        );
    }

    /**
     * Поддерево таблиц изменения по плану `UpdatePlanner::getEntities()`.
     */
    public function getUpdateEntities(UpdateEntityJoinNode|UpdateEntityNode|UpdateOptionalEntityNode $plan): EntityWriterInterface
    {
        if ($plan instanceof UpdateEntityJoinNode) {
            return new UpdateEntityJoinWriter(
                relation: $plan->relation,
                main: $this->getUpdateEntities(plan: $plan->main),
                joined: $this->getUpdateEntities(plan: $plan->joined),
            );
        }
        if ($plan instanceof UpdateOptionalEntityNode) {
            return new UpdateOptionalEntityWriter(
                update: $this->getUpdateEntity(plan: $plan->update),
                insert: new InsertEntityWriter(
                    pdo: $this->pdo,
                    entity: $plan->insert->entity,
                    columns: $plan->insert->columns,
                ),
            );
        }

        return $this->getUpdateEntity(plan: $plan);
    }

    private function getUpdateEntity(UpdateEntityNode $plan): UpdateEntityWriter
    {
        return new UpdateEntityWriter(
            pdo: $this->pdo,
            entity: $plan->entity,
            columns: $plan->columns,
            key: $plan->key,
            returning: $plan->returning,
        );
    }
}
