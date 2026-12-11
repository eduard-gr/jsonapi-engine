<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Executor\Delete\ManualDeleteResourceWriter;
use Ggs\JsonApiEngine\Executor\Insert\InsertReferenceJoinWriter;
use Ggs\JsonApiEngine\Executor\Insert\ManualInsertResourceWriter;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Executor\Update\EntityThrowIfNotRelatedWriter;
use Ggs\JsonApiEngine\Executor\Update\ManualUpdateResourceWriter;
use Ggs\JsonApiEngine\Executor\Update\UpdateReferenceJoinWriter;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Model\RowLock;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\AbstractEntityReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceNode;
use Ggs\JsonApiEngine\Plan\Write\EntityThrowIfUnlistedJoinNode;
use Ggs\JsonApiEngine\Plan\Write\KeepEntityNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteLinkedKeyNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use LogicException;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Собирает по плану записи (`Plan\Write\WritePlanner`) дерево исполнителей (`…Writer`). Пара к ReaderBuilder: тот
 * строит читателей по плану SELECT.
 *
 * Поток: неизменяемое дерево плана → `WriteRootWriter` (`getRoot()`) над деревом `PushExecutorInterface` на одно
 * выполнение (план переиспользуемый). Чего нет в плане, даёт вызывающий: корни дерева операций.
 *
 * Узел плана и исполнитель соответствуют по основе имени: `WriteRootNode` → `WriteRootWriter`,
 * `EntityRouteParentNode` → `EntityRouteParentWriter` (звенья пути с их id — из плана), `WriteJoinNode` →
 * `WriteJoinWriter`, наследники `AbstractEntityReplaceJoinNode` (связь «один ко многим» у владельца, который уже
 * есть в базе) — `EntityManualReplaceJoinNode` → `EntityManualReplaceJoinWriter`, `EntityThrowIfUnlistedJoinNode` →
 * `EntityThrowIfUnlistedJoinWriter` (места детей у них может не быть), `Plan\Update\EntityThrowIfNotRelatedNode` →
 * `EntityThrowIfNotRelatedWriter` над `UpdateReferenceJoinWriter` (его узел `UpdateReferenceJoinNode` стоит только
 * под проверкой), `Plan\Insert\InsertReferenceJoinNode` (новая цель ссылки вместе с её владельцем) →
 * `InsertReferenceJoinWriter`, `EntityManualReplaceNode` (замена связи «к одному») → `EntityManualReplaceWriter` с
 * объектом ресурса ребёнка из контейнера, `WriteOperationNode` → `WriteOperationWriter`; ветви места —
 * `ManualInsertResourceNode` → `ManualInsertResourceWriter`, `ManualUpdateResourceNode` →
 * `ManualUpdateResourceWriter`, `ManualDeleteResourceNode` → `ManualDeleteResourceWriter`, `KeepEntityNode` →
 * `KeepEntityWriter`, `WriteLinkedKeyNode` (сторож над ветвью) → `WriteLinkedKeyWriter`.
 *
 * Записи в базу библиотека не выполняет: вставку, изменение и удаление ресурса делает его метод (`insert()`,
 * `update()`, `delete()`), исполнители `Manual…ResourceWriter` только вызывают его. Запросы самой библиотеки при
 * записи — чтение: родитель вложенного маршрута, дети владельца при записи списка, текущий ребёнок при замене связи
 * «к одному», оставленный ребёнок, принадлежность цели ссылки. Этим исполнителям сборщик даёт PDO.
 *
 * Блокировка: блокировать ли строки таблицы, объявляет её сущность — `#[Entity(lock: …)]`, по умолчанию да
 * (`Model\RowLock::ForUpdate`; строка родителя вложенного маршрута блокируется `FOR KEY SHARE`). `SELECT … FOR KEY
 * SHARE` в PostgreSQL требует у роли права `UPDATE` на таблицу; сущность таблицы, на которую его нет, объявляет
 * `RowLock::None`, и родитель вложенного маршрута над ней проверяется обычным `SELECT` (есть ли он и виден ли). Без
 * блокировки родителя могут удалить между проверкой и вставкой — тогда вставку остановит внешний ключ базы
 * (`WriteConstraintException`, 404), если он есть. Флаг `lock` сборщика — общий выключатель этой проверки: false —
 * база блокировок строк не знает (SQLite), объявления сущностей не действуют. Чтение детей связи «один ко многим»
 * (`AbstractEntityReplaceJoinWriter`) флаг сборщика не слушает — только `RowLock` сущности детей.
 *
 * Контейнер зависимостей (PSR-11) — источник объектов клиентских классов, как у `ReaderBuilder`: объект по имени
 * класса даёт сборщик, создаёт его контейнер приложения. Так сборщик берёт ресурсы: в плане ресурс — имя класса, а
 * исполнители, которые вызывают его метод (`ManualInsertResourceWriter`, `ManualUpdateResourceWriter`,
 * `ManualDeleteResourceWriter`, `EntityManualReplaceWriter`), получают объект `container->get(класс ресурса)` —
 * всегда, и у ресурса без зависимостей тоже. Ресурса нет в контейнере — исключение контейнера; контейнер отдал объект
 * другого класса или без интерфейса операции — LogicException; обе — при сборке. Остальным исполнителям хватает
 * имени класса: они читают только описание.
 *
 * Ресурс над чужим источником (`Model\ForeignDataSource`) пишется так же, как любой другой, — своим методом;
 * вызывать источник или нет, решает метод. Аргументов маршрута сборщик не принимает: id ресурсов пути вложенного
 * маршрута лежат в плане (`EntityRouteParentNode`), остальное приложение передаёт своим сервисам само.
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
     * Корень записи. Значения, которых нет в плане, даёт вызывающий: корни дерева операций.
     *
     * @param list<WriteOperation> $statements разобранный запрос клиента — корни дерева операций
     */
    public function getRoot(WriteRootNode $plan, array $statements): WriteRootWriter
    {
        return new WriteRootWriter(
            root: $this->build(plan: $plan->input),
            statements: $statements,
            route: $plan->route === null ? null : new EntityRouteParentWriter(
                pdo: $this->pdo,
                links: $plan->route->links,
                // Блокируется только строка родителя — ближайшего предка
                lock: $this->isLocked(resource: $plan->route->links[0]->resource),
            ),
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

        return $entity !== null && $entity::getLock() === RowLock::ForUpdate;
    }

    /**
     * Дерево уровня ресурсов: связи, замены и развилки мест.
     */
    public function build(WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $plan): PushExecutorInterface
    {
        if ($plan instanceof EntityThrowIfNotRelatedNode) {
            return new EntityThrowIfNotRelatedWriter(
                pdo: $this->pdo,
                resource: $plan->resource,
                target: $plan->target,
                name: $plan->name,
                relation: $plan->relation,
                input: new UpdateReferenceJoinWriter(
                    name: $plan->input->name,
                    owner: $this->build(plan: $plan->input->owner),
                    target: $this->build(plan: $plan->input->target),
                ),
            );
        }
        if ($plan instanceof InsertReferenceJoinNode) {
            return new InsertReferenceJoinWriter(
                name: $plan->name,
                relation: $plan->relation,
                owner: $this->build(plan: $plan->owner),
                target: $this->build(plan: $plan->target),
            );
        }
        if ($plan instanceof WriteJoinNode) {
            return new WriteJoinWriter(
                name: $plan->name,
                relation: $plan->relation,
                parent: $this->build(plan: $plan->parent),
                child: $this->build(plan: $plan->child),
            );
        }
        if ($plan instanceof AbstractEntityReplaceJoinNode) {
            return $this->getReplaceJoinWriter(plan: $plan);
        }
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
                input: $this->build(plan: $plan->input),
            );
        }

        return new WriteOperationWriter(
            resource: $plan->resource,
            add: $plan->add === null ? null : $this->getBranchWriter(plan: $plan->add),
            update: $plan->update === null ? null : $this->getBranchWriter(plan: $plan->update),
            keep: $plan->keep === null ? null : $this->getBranchWriter(plan: $plan->keep),
            remove: $plan->remove === null ? null : $this->getBranchWriter(plan: $plan->remove),
        );
    }

    /**
     * Исполнитель связи «один ко многим» у владельца, который уже есть в базе: класс — по классу узла плана, входы у
     * обоих одинаковые. Места детей может не быть (`child: null`).
     *
     * @throws LogicException если класс узла неизвестен
     */
    private function getReplaceJoinWriter(AbstractEntityReplaceJoinNode $plan): AbstractEntityReplaceJoinWriter
    {
        $parent = $this->build(plan: $plan->parent);
        $child = $plan->child === null ? null : $this->build(plan: $plan->child);
        if ($plan instanceof EntityManualReplaceJoinNode) {
            return new EntityManualReplaceJoinWriter(
                pdo: $this->pdo,
                name: $plan->name,
                relation: $plan->relation,
                resource: $plan->resource,
                parent: $parent,
                child: $child,
            );
        }
        if ($plan instanceof EntityThrowIfUnlistedJoinNode) {
            return new EntityThrowIfUnlistedJoinWriter(
                pdo: $this->pdo,
                name: $plan->name,
                relation: $plan->relation,
                resource: $plan->resource,
                parent: $parent,
                child: $child,
            );
        }

        throw new LogicException('Unknown join node ' . $plan::class);
    }

    /**
     * Исполнитель ветви места или сторож над ней: вставка, изменение и удаление — вызов метода ресурса
     * (`Manual…ResourceNode`), поиск оставленного ребёнка — запрос библиотеки (`KeepEntityNode`).
     *
     * @throws LogicException если объект ресурса из контейнера не реализует интерфейс операции
     */
    private function getBranchWriter(
        ManualInsertResourceNode|ManualUpdateResourceNode|KeepEntityNode|ManualDeleteResourceNode|WriteLinkedKeyNode $plan,
    ): PushExecutorInterface {
        if ($plan instanceof WriteLinkedKeyNode) {
            return new WriteLinkedKeyWriter(
                key: $plan->key,
                input: $this->getBranchWriter(plan: $plan->input),
            );
        }
        if ($plan instanceof KeepEntityNode) {
            return new KeepEntityWriter(
                pdo: $this->pdo,
                resource: $plan->resource,
            );
        }
        $resource = $this->getResource(resource: $plan->resource);
        if ($plan instanceof ManualInsertResourceNode) {
            if (!$resource instanceof InsertInterface) {
                throw new LogicException("{$plan->resource} does not implement " . InsertInterface::class);
            }

            return new ManualInsertResourceWriter(
                resource: $resource,
            );
        }
        if ($plan instanceof ManualUpdateResourceNode) {
            if (!$resource instanceof UpdateInterface) {
                throw new LogicException("{$plan->resource} does not implement " . UpdateInterface::class);
            }

            return new ManualUpdateResourceWriter(
                resource: $resource,
            );
        }
        if (!$resource instanceof DeleteInterface) {
            throw new LogicException("{$plan->resource} does not implement " . DeleteInterface::class);
        }

        return new ManualDeleteResourceWriter(
            resource: $resource,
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
}
