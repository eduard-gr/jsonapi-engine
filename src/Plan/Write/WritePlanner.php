<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Schema\SchemaLink;
use Ggs\JsonApiEngine\Schema\Schema;
use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateReferenceJoinNode;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\Relationship;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use LogicException;

/**
 * Планировщик записи (POST, PATCH, DELETE): ресурс точки входа + дерево операций (`Parser\Write\WriteDocumentParser`)
 * → план (неизменяемые узлы `Plan\Write`, `Plan\Insert`, `Plan\Update`, `Plan\Delete`). Исполнителей по плану строит
 * `Executor\Write\WriterBuilder`.
 *
 * Поток: класс ресурса, корни дерева операций (+ путь вложенного маршрута) → `WriteRootNode` над
 * `WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode`. Корни — одно место (несколько корней POST — объединение).
 * Вложенный маршрут — схема адреса (`Schema\Schema`), тот же объект, что у чтения и у парсера: её предки
 * с их id из адреса ложатся в план
 * узлом `EntityRouteParentNode` (значения пути — единственные значения в плане записи; id и атрибутов операций в нём
 * по-прежнему нет). Своё у записи: родитель проверяется до первой записи, а не при пустом результате.
 *
 * План строится по форме дерева операций (как план SELECT — по дереву запроса с его `include`): место — ресурс и все
 * его операции этого места (корень; все дети одной связи у всех родителей места). У места:
 *  - `WriteOperationNode` с ветвями только тех операций, что встретились в месте (`InsertOperation` → `add`: лист
 *    `ManualInsertResourceNode` — ресурс создаёт свою модель методом `insert()` (`Resource\InsertInterface`);
 *    `UpdateOperation` → `update`: лист `ManualUpdateResourceNode` — метод `update()` (`Resource\UpdateInterface`);
 *    `KeepOperation` → `keep`: `KeepEntityNode` — ресурс только ищут запросом библиотеки; `DeleteOperation` →
 *    `remove`: лист `ManualDeleteResourceNode` — метод `delete()` (`Resource\DeleteInterface`));
 *  - связи, которые есть хотя бы у одного элемента места, — левый глубокий список над ним, в порядке объявления в
 *    `getRelationships()`. Связи по внешнему ключу (ссылки, `references` операции) пишет метод ресурса вместе с
 *    атрибутами, узла нет. Связи по владению:
 *      - «один ко многим», которую прислал хотя бы один владелец, уже существующий в базе
 *        (`RelationshipOperation::$replace`), — один узел, наследник `AbstractEntityReplaceJoinNode`: список такой
 *        связи — её полный состав, и узел сам проверяет список и решает судьбу детей, которых клиент не назвал.
 *        Какой наследник — по ресурсу детей: реализует `Resource\DeleteInterface` — `EntityManualReplaceJoinNode`
 *        (неназванных удаляет метод `delete()` ресурса); не реализует — `EntityThrowIfUnlistedJoinNode` (неназванный
 *        — 403). Его `child` — место изменяемых и новых детей: оставленные (`KeepOperation`) в него не уходят;
 *        отправлять нечего — `child` нет. У `EntityManualReplaceJoinNode` место есть всегда и с ветвью `remove`:
 *        операции удаления создаёт исполнитель;
 *      - «один ко многим» только у новых владельцев (POST, вставленный ребёнок) — `WriteJoinNode`: детей в базе у
 *        них нет, узел только передаёт новых;
 *      - «к одному»: `EntityManualReplaceNode`, если связь заменяет ребёнка хотя бы у одного элемента места
 *        (`lid`, `null`) — текущего ребёнка находит запрос библиотеки, удаляет метод `delete()` его ресурса; потом
 *        `WriteJoinNode`, если есть хотя бы один ребёнок; замена на `null` — узел замены без узла связи.
 *    Порядок выполнения у всех один: владелец, удаление, дети;
 *  - изменение цели связи-ссылки `OneToOne` через её владельца (в операции цель лежит в связи по внешнему ключу —
 *    так её кладёт парсер, когда ресурс цели прислан в `included`) — два узла под эту операцию:
 *    `Plan\Update\EntityThrowIfNotRelatedNode` над `Plan\Update\UpdateReferenceJoinNode(owner: место ресурса со
 *    всем собранным под ним, target: место цели без колонок связи)`. Порядок выполнения: проверка связи одним
 *    `SELECT` — ресурс места — цель. Ключ такой связи лежит у ресурса места, поэтому `WriteJoinNode` здесь не
 *    годится: он потребовал бы от `update()` ресурса вернуть колонку ссылки. Связь не `OneToOne`, операция цели не
 *    изменение, ресурс места над чужим источником — `LogicException`;
 *  - создание цели связи-ссылки `OneToOne` вместе с её владельцем (в операции нового ресурса цель лежит в связи по
 *    внешнему ключу вставкой — так её кладёт парсер, когда цель названа `lid`) — узел под эту операцию:
 *    `Plan\Insert\InsertReferenceJoinNode(owner: место ресурса со всем собранным под ним, target: место цели без
 *    колонок связи)`. Порядок выполнения обратный связи по владению: цель со своими детьми, затем ресурс места —
 *    ключ связи лежит у ресурса места, и идентификатор цели он получает обычной ссылкой в операции. Узел встаёт в
 *    цепочку места там, где связь объявлена; порядок от этого не зависит — цель всегда пишется раньше всего, что
 *    под узлом. Связь не `OneToOne`, замена, новая цель у ресурса, который не вставляется, — `LogicException`;
 *    вставки и изменения цели одной связи в одном месте вместе не планируются (`LogicException`).
 *
 * Колонки связи: место ребёнка получит от родителя `relation[1]` связи (корень под вложенным маршрутом — колонку
 * маршрута). Ветви `add`, `update` и `remove` выполняет метод ресурса: колонки связи приходят ему в `$link`, и
 * принадлежность родителю проверяет он сам — планировщик их для этих ветвей не проверяет. Для ветви `keep`
 * (запрос библиотеки) колонка связи должна лежать в главной таблице ресурса, иначе принадлежность родителю не
 * проверить: проверка одна, здесь, несоответствие — LogicException; исполнитель её не повторяет. Если первичный ключ
 * ресурса и есть колонка связи (`delivery.certificate_id`), ветви `update`, `keep` и `remove` оборачиваются в
 * `WriteLinkedKeyNode`: id операции сверяется с ключом родителя.
 *
 * Запись ресурса — только его метод: по классу ресурса (`is_a(…, InsertInterface::class)` и так же
 * `UpdateInterface`, `DeleteInterface`) ветвь `add`, `update` или `remove` получает лист `ManualInsertResourceNode`,
 * `ManualUpdateResourceNode` или `ManualDeleteResourceNode`; ресурс без интерфейса операции в такой ветви —
 * LogicException (парсер такой документ отклоняет, 403). Под листом нет ни таблиц, ни источника: `INSERT`,
 * `UPDATE` и `DELETE` библиотека не строит. Связи ресурса строятся как обычно: детям нужны ключи, которые вернёт
 * метод. Удаление детей тоже всегда идёт через метод `delete()` их ресурса, а не SQL-запросом мимо него: у связи
 * «один ко многим» — `EntityManualReplaceJoinNode`, у замены связи «к одному» — `EntityManualReplaceNode`.
 *
 * Вид источника ресурса для ветвей `add`, `update` и `remove` не важен: ресурс над чужим источником
 * (`Model\ForeignDataSource`) пишется так же, как любой другой, — своим методом. Вид источника важен там, где
 * библиотека читает сама (несоответствие — LogicException):
 *  - ветвь `keep` у ресурса над чужим источником не планируется: оставленного ребёнка находит SQL по главной
 *    таблице;
 *  - связь «один ко многим» у владельца, который уже есть в базе, и замена связи «к одному» не ставятся над детьми
 *    из чужого источника: детей владельца находит SQL-запрос, которого у источника нет. Следствие: детей над чужим
 *    источником через существующего владельца записать нельзя — их пишут через нового владельца или своим адресом;
 *  - изменение цели связи-ссылки через владельца над чужим источником: проверке связи нужен SQL его модели;
 *  - вложенный маршрут с чужим источником на любой стороне не планируется: родителя из маршрута проверяет SQL
 *    (`EntityRouteParentNode`) — такой адрес отклоняет схема (`Schema\Schema::getLinks()`).
 *
 * Порядок объявления связей — порядок записи: связь, таблицы которой ссылаются на таблицы другой связи того же
 * владельца, объявляется позже.
 *
 * Форма плана говорит, что в месте бывает; для какого элемента — данные: класс операции выбирает ветвь
 * `WriteOperationNode`, `RelationshipOperation::$replace` — выполнять ли удаление в `EntityManualReplaceNode`, класс
 * операции владельца — читать ли детей владельца в узле связи «один ко многим» (у вставленного их нет). Поэтому
 * вставка, изменение, поиск и удаление в одной связи — один узел места с четырьмя ветвями. План зависит от формы документа,
 * поэтому строится на каждый запрос, но значений операций (id, атрибутов) в нём нет: один план годится для любого
 * запроса той же формы по тому же адресу (id ресурсов пути маршрута — в плане, в `EntityRouteParentNode`). Циклов нет: дерево операций — дерево (это гарантирует парсер). Вход проверен парсером; несоответствие
 * (ресурс без `Resource\InsertInterface` в ветви `add`, неизвестная связь) — LogicException.
 */
final class WritePlanner
{
    /**
     * @param class-string<AbstractResource> $resource   ресурс точки входа
     * @param list<WriteOperation>           $statements разобранный запрос клиента — корни дерева операций:
     *                                                   результат `InsertDocumentParser::parse()` либо `[statement]` от
     *                                                   `UpdateDocumentParser` или `DeleteDocumentParser`
     * @param Schema|null                    $schema     схема адреса, тот же объект, что получил парсер (и что
     *                                                   получает `Plan\Select\SelectPlanner::plan()` при чтении):
     *                                                   ресурс точки входа и его предки с их id; null — маршрут не
     *                                                   вложенный. Из схемы берутся только предки: id самого ресурса
     *                                                   живёт в операции — парсер взял его из этой же схемы
     * @throws LogicException если адрес схемы ведёт не к ресурсу точки входа, схема нарушает правила адреса или
     *                        колонка связи предка не в его главной таблице
     */
    public function plan(string $resource, array $statements, ?Schema $schema = null): WriteRootNode
    {
        $links = [];
        if ($schema !== null) {
            // Тот же узел, что выбрал парсер: создание — первый узел без id, изменение и удаление — последний с id
            $is_insert = array_all($statements, static fn(WriteOperation $statement): bool => $statement instanceof InsertOperation);
            $node = $is_insert ? $schema->getCollectionNode() : $schema->getResourceNode();
            if ($node->resource !== $resource) {
                throw new LogicException("Schema of the address leads to {$node->resource}, the entry point is {$resource}");
            }
            $links = $schema->getLinks(node: $node);
        }
        self::checkRoute(links: $links);

        return new WriteRootNode(
            input: $this->getPlace(
                resource: $resource,
                operations: $statements,
                // Корень получает колонку связи только от родителя вложенного маршрута
                link_columns: $links === [] ? [] : [$links[0]->column],
            ),
            route: $links === [] ? null : new EntityRouteParentNode(
                links: $links,
            ),
        );
    }

    /**
     * Предок проверяется запросом к главной таблице своего ребёнка по пути: колонка связи с предком должна быть в ней.
     *
     * @param list<SchemaLink> $links предки от ближайшего
     * @throws LogicException если колонка связи лежит в другой таблице модели
     */
    private static function checkRoute(array $links): void
    {
        foreach (\array_slice($links, 1) as $position => $ancestor) {
            // Ребёнок предка — предыдущее (более близкое) звено
            $child = $links[$position]->resource;
            $entity = ModelTree::of($child)->getRootEntity();
            if ($entity === null || !isset($entity::getColumns()[$ancestor->column])) {
                throw new LogicException(
                    "Address {$ancestor->resource} → {$child}: link column {$ancestor->column} is not in the main table of {$child}",
                );
            }
        }
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<WriteOperation>   $operations   операции этого места
     * @param list<string>           $link_columns колонки связи, которые место получит от родителя (`relation[1]`
     *                                             связи или вложенного маршрута); пусто — родителя нет
     * @param bool                   $is_removed   ветвь `remove` нужна, даже если операций удаления среди `operations`
     *                                             нет: их создаст исполнитель связи (`EntityManualReplaceJoinNode`)
     * @throws LogicException если колонка связи не годится ветвям места (см. `checkLinkColumns()`)
     */
    private function getPlace(
        string $resource,
        array $operations,
        array $link_columns,
        bool $is_removed = false,
    ): WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode {
        $inserts = array_any(
            $operations,
            static fn(WriteOperation $operation): bool => $operation instanceof InsertOperation,
        );
        $updates = array_any(
            $operations,
            static fn(WriteOperation $operation): bool => $operation instanceof UpdateOperation,
        );
        $keeps = array_any(
            $operations,
            static fn(WriteOperation $operation): bool => $operation instanceof KeepOperation,
        );
        $deletes = $is_removed || array_any(
            $operations,
            static fn(WriteOperation $operation): bool => $operation instanceof DeleteOperation,
        );
        // Вставку, изменение и удаление выполняет метод ресурса — принадлежность родителю проверяет он сам; поиск
        // (`keep`) выполняет запрос библиотеки по главной таблице, и колонка связи должна лежать в ней
        if ($keeps) {
            self::checkLinkColumns(resource: $resource, link_columns: $link_columns);
        }
        // Первичный ключ ресурса — сама колонка связи: id операции обязан совпасть с ключом родителя
        $linked_key = \in_array($resource::getPrimaryKeyColumnName(), $link_columns, true) ? $resource::getPrimaryKeyColumnName() : null;

        $node = new WriteOperationNode(
            resource: $resource,
            add: $inserts
                ? new ManualInsertResourceNode(
                    resource: self::getWritable(resource: $resource, interface: InsertInterface::class),
                )
                : null,
            update: $updates
                ? self::getGuardedBranch(
                    linked_key: $linked_key,
                    branch: new ManualUpdateResourceNode(
                        resource: self::getWritable(resource: $resource, interface: UpdateInterface::class),
                    ),
                )
                : null,
            keep: $keeps
                ? self::getGuardedBranch(
                    linked_key: $linked_key,
                    branch: new KeepEntityNode(
                        resource: $resource,
                    ),
                )
                : null,
            remove: $deletes
                ? self::getGuardedBranch(
                    linked_key: $linked_key,
                    branch: new ManualDeleteResourceNode(
                        resource: self::getWritable(resource: $resource, interface: DeleteInterface::class),
                    ),
                )
                : null,
        );

        foreach (array_keys($resource::getRelationships()) as $name) {
            $name = (string) $name;
            // Связи по владению и изменение цели связи-ссылки `OneToOne`; сама ссылка (связь по внешнему ключу без
            // ресурса в included) лежит в `references`, её пишет метод ресурса
            $present = array_values(array_filter(
                array_map(
                    static fn(WriteOperation $operation): ?RelationshipOperation => $operation->getRelationship(
                        name: $name,
                    ),
                    $operations,
                ),
                static fn(?RelationshipOperation $relationship): bool => $relationship !== null,
            ));
            if ($present === []) {
                continue;
            }
            $relationship = $resource::getRelationship($name)
                ?? throw new LogicException("{$resource}: unknown relationship {$name}");
            /** @var array{0: string, 1: string} $relation */
            $relation = $relationship->relation;
            $children = array_merge(...array_map(
                static fn(RelationshipOperation $present_relationship): array => $present_relationship->children,
                $present,
            ));
            $replaces = array_any(
                $present,
                static fn(RelationshipOperation $present_relationship): bool => $present_relationship->replace,
            );
            // Связь по внешнему ключу среди операций, все операции цели — вставки: документ создаёт цель ссылки
            // вместе с её владельцем (парсер кладёт сюда только новую цель связи `OneToOne` нового ресурса). Ключ
            // связи лежит у ресурса места, поэтому цель пишется раньше него и отдаёт ему идентификатор ссылкой
            $inserts_target = $children !== [] && !array_any(
                $children,
                static fn(WriteOperation $child): bool => !$child instanceof InsertOperation,
            );
            if ($resource::getForeignRelationship($name) !== null && $inserts_target) {
                $node = self::getReferenceInsert(
                    resource: $resource,
                    name: $name,
                    relationship: $relationship,
                    operations: $operations,
                    is_replaced: $replaces,
                    owner: $node,
                    target: $this->getPlace(
                        resource: $relationship->resource,
                        operations: $children,
                        link_columns: [],
                    ),
                );
                continue;
            }
            // Связь по внешнему ключу среди операций — документ изменяет цель ссылки через её владельца (парсер
            // кладёт сюда только изменение цели связи `OneToOne`). Ключ связи лежит у ресурса места, поэтому привязкой
            // её не проверить: над местом встаёт проверка связи, под ней — два изменения без привязки
            if ($resource::getForeignRelationship($name) !== null) {
                $node = self::getReferenceUpdate(
                    resource: $resource,
                    name: $name,
                    relationship: $relationship,
                    children: $children,
                    is_replaced: $replaces,
                    owner: $node,
                    target: $children === [] ? null : $this->getPlace(
                        resource: $relationship->resource,
                        operations: $children,
                        link_columns: [],
                    ),
                );
                continue;
            }
            // Список «один ко многим» у владельца, который уже есть в базе, — полный состав связи: один узел связи
            // и проверяет список, и решает судьбу неназванных детей. Отдельного узла замены под ним нет
            if ($replaces && $relationship instanceof OneToMany) {
                $node = $this->getReplaceJoin(
                    resource: $resource,
                    name: $name,
                    relationship: $relationship,
                    children: $children,
                    parent: $node,
                );
                continue;
            }
            // Замена связи «к одному»: текущего ребёнка находит запрос библиотеки, удаляет метод `delete()` ресурса
            if ($replaces) {
                if (ModelTree::of($relationship->resource)->isForeignData()) {
                    throw new LogicException(
                        "{$resource}::{$name}: full replacement of children kept in a foreign data source is not supported",
                    );
                }
                $node = new EntityManualReplaceNode(
                    name: $name,
                    relation: $relation,
                    child_resource: self::getWritable(resource: $relationship->resource, interface: DeleteInterface::class),
                    input: $node,
                );
            }
            if ($children !== []) {
                $node = new WriteJoinNode(
                    name: $name,
                    relation: $relation,
                    parent: $node,
                    child: $this->getPlace(
                        resource: $relationship->resource,
                        operations: $children,
                        link_columns: [$relation[1]],
                    ),
                );
            }
        }

        return $node;
    }

    /**
     * Узел связи «один ко многим» у владельца, который уже есть в базе: один из наследников
     * `AbstractEntityReplaceJoinNode` — по тому, как ресурс детей удаляется.
     *
     * Место детей получает только изменяемых и новых: оставленных (`KeepOperation`) исполнитель связи в него не
     * отправляет, ветви `keep` у места нет. Отправлять нечего — места нет (`child: null`). Исключение — ресурс детей,
     * который удаляет себя сам: его место есть всегда и всегда с ветвью `remove`, операции удаления создаёт
     * исполнитель связи.
     *
     * @param class-string<AbstractResource> $resource ресурс места (владелец)
     * @param list<WriteOperation>           $children операции детей связи у всех владельцев места
     * @throws LogicException если дети лежат в чужом источнике или колонка связи не в главной таблице ребёнка —
     *                        детей владельца находит SQL по этой таблице
     */
    private function getReplaceJoin(
        string $resource,
        string $name,
        Relationship $relationship,
        array $children,
        WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $parent,
    ): AbstractEntityReplaceJoinNode {
        $child_resource = $relationship->resource;
        /** @var array{0: string, 1: string} $relation */
        $relation = $relationship->relation;
        $entity = ModelTree::of($child_resource)->getRootEntity();
        if ($entity === null) {
            throw new LogicException(
                "{$resource}::{$name}: full replacement of children kept in a foreign data source is not supported",
            );
        }
        if (!isset($entity::getColumns()[$relation[1]])) {
            throw new LogicException("{$entity}: link column {$relation[1]} is not in the main table of {$child_resource}");
        }
        // Ребёнок с `DeleteInterface` удаляется своим методом; без него неназванных детей удалить нечем — отказ
        $is_deletable = is_a($child_resource, DeleteInterface::class, true);
        $written = array_values(array_filter(
            $children,
            static fn(WriteOperation $child): bool => !$child instanceof KeepOperation,
        ));
        $child = $written === [] && !$is_deletable
            ? null
            : $this->getPlace(
                resource: $child_resource,
                operations: $written,
                link_columns: [$relation[1]],
                is_removed: $is_deletable,
            );
        if ($is_deletable) {
            return new EntityManualReplaceJoinNode(
                name: $name,
                relation: $relation,
                resource: $child_resource,
                parent: $parent,
                child: $child,
            );
        }

        return new EntityThrowIfUnlistedJoinNode(
            name: $name,
            relation: $relation,
            resource: $child_resource,
            parent: $parent,
            child: $child,
        );
    }

    /**
     * Изменение цели связи-ссылки через её владельца: `EntityThrowIfNotRelatedNode` (проверка связи до изменений) над
     * `UpdateReferenceJoinNode` (ресурс места, затем цель).
     *
     * @param class-string<AbstractResource> $resource     ресурс места
     * @param list<WriteOperation>           $children     операции цели
     * @throws LogicException если связь не `OneToOne`, операция цели — не изменение, или ресурс места над чужим
     *                        источником (проверке нужен SQL его модели)
     */
    private static function getReferenceUpdate(
        string $resource,
        string $name,
        Relationship $relationship,
        array $children,
        bool $is_replaced,
        WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $owner,
        WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode|null $target,
    ): EntityThrowIfNotRelatedNode {
        if (!$relationship instanceof OneToOne) {
            throw new LogicException("{$resource}::{$name}: a reference target is changed only through OneToOne");
        }
        $is_update = !array_any($children, static fn(WriteOperation $child): bool => !$child instanceof UpdateOperation);
        if ($target === null || $is_replaced || !$is_update) {
            throw new LogicException("{$resource}::{$name}: a reference target can only be updated");
        }
        if (ModelTree::of($resource)->isForeignData()) {
            throw new LogicException("{$resource}::{$name}: the relationship check needs a model of entities");
        }
        /** @var array{0: string, 1: string} $relation */
        $relation = $relationship->relation;

        return new EntityThrowIfNotRelatedNode(
            resource: $resource,
            target: $relationship->resource,
            name: $name,
            relation: $relation,
            input: new UpdateReferenceJoinNode(
                name: $name,
                owner: $owner,
                target: $target,
            ),
        );
    }

    /**
     * Создание цели связи-ссылки вместе с её владельцем: `InsertReferenceJoinNode` (цель, затем ресурс места).
     *
     * @param class-string<AbstractResource> $resource   ресурс места
     * @param list<WriteOperation>           $operations операции места
     * @throws LogicException если связь не `OneToOne`, связь заменяется или новая цель названа у ресурса, который
     *                        не вставляется
     */
    private static function getReferenceInsert(
        string $resource,
        string $name,
        Relationship $relationship,
        array $operations,
        bool $is_replaced,
        WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $owner,
        WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $target,
    ): InsertReferenceJoinNode {
        if (!$relationship instanceof OneToOne) {
            throw new LogicException("{$resource}::{$name}: a reference target is created only through OneToOne");
        }
        $is_owner_new = !array_any(
            $operations,
            static fn(WriteOperation $operation): bool => !$operation instanceof InsertOperation
                && ($operation->getRelationship(name: $name)?->children ?? []) !== [],
        );
        if ($is_replaced || !$is_owner_new) {
            throw new LogicException("{$resource}::{$name}: a reference target is created only together with its owner");
        }
        /** @var array{0: string, 1: string} $relation */
        $relation = $relationship->relation;

        return new InsertReferenceJoinNode(
            name: $name,
            relation: $relation,
            owner: $owner,
            target: $target,
        );
    }

    /**
     * Ветвь места как есть или под сторожем `WriteLinkedKeyNode`, если первичный ключ ресурса — колонка связи.
     *
     * @template TBranch of ManualUpdateResourceNode|KeepEntityNode|ManualDeleteResourceNode
     * @param TBranch $branch
     * @return TBranch|WriteLinkedKeyNode
     */
    private static function getGuardedBranch(
        ?string $linked_key,
        ManualUpdateResourceNode|KeepEntityNode|ManualDeleteResourceNode $branch,
    ): ManualUpdateResourceNode|KeepEntityNode|ManualDeleteResourceNode|WriteLinkedKeyNode {
        if ($linked_key === null) {
            return $branch;
        }

        return new WriteLinkedKeyNode(
            key: $linked_key,
            input: $branch,
        );
    }

    /**
     * Колонки связи места годятся ветви `keep`: поиск оставленного ребёнка — запрос библиотеки по главной таблице
     * ресурса, и принадлежность родителю он проверяет по этим колонкам. Имена колонок известны по связи, поэтому
     * проверка одна, при построении плана. Ветви `add`, `update` и `remove` выполняет метод ресурса: колонки связи
     * приходят ему в `$link`, и что с ними делать, решает он.
     *
     * @param class-string<AbstractResource> $resource
     * @param list<string>                   $link_columns
     * @throws LogicException если ресурс лежит в чужом источнике или колонка связи не в его главной таблице
     */
    private static function checkLinkColumns(string $resource, array $link_columns): void
    {
        $main = ModelTree::of($resource)->getRootEntity()
            ?? throw new LogicException("{$resource}: a kept child is found by SQL, a foreign data source has none");
        foreach ($link_columns as $column) {
            if (!isset($main::getColumns()[$column])) {
                throw new LogicException("{$main}: link column {$column} is not in the main table of {$resource}");
            }
        }
    }

    /**
     * Ресурс, который выполняет операцию своим методом: реализует её интерфейс (`Resource\InsertInterface`,
     * `UpdateInterface`, `DeleteInterface`). Другого способа записать ресурс в библиотеке нет.
     *
     * @template TInterface of object
     * @param class-string<AbstractResource> $resource
     * @param class-string<TInterface>       $interface
     * @return class-string<AbstractResource&TInterface>
     * @throws LogicException если ресурс интерфейс не реализует: парсер такой документ отклоняет (403), значит дерево
     *                        операций собрано не парсером или не для этого ресурса
     */
    private static function getWritable(string $resource, string $interface): string
    {
        if (!is_a($resource, $interface, true)) {
            throw new LogicException("{$resource} does not implement {$interface}");
        }

        return $resource;
    }
}
