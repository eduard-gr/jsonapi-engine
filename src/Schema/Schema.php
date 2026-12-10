<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Schema;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use LogicException;

/**
 * Схема адреса — дерево из одного класса: ресурс узла, разрешённые пути от него и, если ресурс назван в адресе, его
 * id. Схему строит приложение (контроллер) на каждый запрос; один объект получают парсер и планировщик — и чтения, и
 * записи.
 *
 * Корень — первый ресурс адреса; узел ниже — цель связи, названной ключом у родителя. Имя связи — имя в
 * `AbstractResource::getRelationships()` ресурса родителя: оттуда берётся её описание (вид, колонки, `required`),
 * схема его не повторяет. Ресурс узла ниже корня обязан совпасть с целью этой связи.
 *
 *     // PATCH /certificates/1/domains/2, документ может нести журнал домена
 *     new Schema(
 *         resource: CertificateResource::class,
 *         relationships: [
 *             'domains' => new Schema(
 *                 resource: DomainResource::class,
 *                 relationships: [
 *                     'logs' => new Schema(
 *                         resource: LogResource::class,
 *                     ),
 *                 ],
 *                 id: 2,
 *             ),
 *         ],
 *         id: 1,
 *     )
 *
 * ПУТИ. Из ресурса берётся только ОПИСАНИЕ названной связи; куда идти дальше, решают узлы схемы — глубже описанного
 * ни запись, ни чтение не уходят, хотя ресурс и объявляет связи дальше.
 * Связь, названная в схеме, на этом адресе есть: её можно прислать в документе записи, назвать в `include` и в
 * фильтре наличия, получить ссылкой в ответе.
 * Связи, НЕ названной в схеме, на адресе нет, хотя ресурс её и объявляет: её нельзя прислать, её `required` не
 * действует, её нельзя подключить, а ссылка по внешнему ключу из ответа убирается. Поддерево — самостоятельная схема: его можно собрать один раз и вставить в схемы разных адресов.
 *
 * АДРЕС. Узлы с `id` от корня вниз — цепочка адреса, от дальнего предка к запрошенному ресурсу. Какой узел запрошен,
 * говорит тот, кто схему читает:
 *
 *     PATCH|DELETE /certificates/1/domains/2   getResourceNode()    — последний узел с id (парсеры изменения и удаления)
 *     POST         /certificates/1/domains     getCollectionNode()  — первый узел без id (парсер создания)
 *     GET          …                           getNode(resource)    — тот из двух, чей ресурс запрошен (планировщики)
 *
 * Поэтому одна схема «сертификат 1 → domains» — это и сертификат 1 с его доменами, и домены сертификата 1. Узел с
 * `id` НИЖЕ запрошенного узла коллекции — не шаг адреса, а цель связи-ссылки, которую назначает приложение
 * (`POST /employees/7/accounts`): клиент эту связь не присылает.
 *
 * Правила — здесь, остальным слоям достаётся готовое:
 *  - во всей схеме имя связи объявлено ресурсом узла, а ресурс узла ниже — цель этой связи;
 *  - у предка есть `id` и РОВНО ОДНА связь — следующий шаг адреса;
 *  - эта связь — связь по владению от родителя к ребёнку (`relation[0]` — первичный ключ предка): ребёнок о
 *    родителе ничего не объявляет;
 *  - ни предок, ни его ребёнок не лежат в чужом источнике (предка проверяет SQL).
 * Нарушение — `LogicException`: схему пишет приложение, это не ошибка клиента.
 *
 * Идентификаторы в схеме — целые; строку из адреса превращает в целое `getCanonicalId()`. Иммутабельна.
 */
final readonly class Schema
{
    /**
     * @param class-string<AbstractResource> $resource      ресурс узла
     * @param array<string, Schema>          $relationships имя связи ресурса узла → схема её цели
     * @param int|null                       $id            идентификатор ресурса узла из адреса
     */
    public function __construct(
        public string $resource,
        public array $relationships = [],
        public ?int $id = null,
    ) {}

    /**
     * Запрошенный узел адреса одного ресурса: последний узел с `id` в цепочке от корня.
     *
     * @throws LogicException у корня нет `id` или схема нарушает правила
     */
    public function getResourceNode(): self
    {
        self::validate(node: $this);
        if ($this->id === null) {
            throw new LogicException("Schema of the address of a resource needs the id of {$this->resource}");
        }
        $node = $this;
        while (true) {
            $steps = array_filter($node->relationships, static fn(self $child): bool => $child->id !== null);
            if ($steps === []) {
                return $node;
            }
            // У предка ровно одна связь — та, что ведёт дальше по адресу
            if (\count($node->relationships) !== 1) {
                throw new LogicException("Schema: {$node->resource} {$node->id} is an ancestor of the address and takes exactly one relationship");
            }
            $node = array_values($steps)[0];
        }
    }

    /**
     * Запрошенный узел адреса коллекции: первый узел без `id` в цепочке от корня (корень без `id` — он сам).
     *
     * @throws LogicException цепочка кончается узлом с `id` или схема нарушает правила
     */
    public function getCollectionNode(): self
    {
        self::validate(node: $this);
        $node = $this;
        while ($node->id !== null) {
            if ($node->relationships === []) {
                throw new LogicException("Schema: {$node->resource} {$node->id} is the last node, the address of a collection needs a node without id");
            }
            if (\count($node->relationships) !== 1) {
                throw new LogicException("Schema: {$node->resource} {$node->id} is an ancestor of the address and takes exactly one relationship");
            }
            $node = array_values($node->relationships)[0];
        }

        return $node;
    }

    /**
     * Запрошенный узел по запрошенному ресурсу — для тех, кто знает ресурс, но не вид адреса (планировщики, сверка
     * `include`): узел адреса ресурса, если это его ресурс, иначе узел адреса коллекции. Есть `id` у найденного узла —
     * запрошен один ресурс, нет — коллекция. Когда оба узла одного ресурса (ресурс вложен сам в себя), выбирается
     * адрес ресурса.
     *
     * @param class-string<AbstractResource> $resource
     * @throws LogicException адрес схемы не ведёт к этому ресурсу
     */
    public function getNode(string $resource): self
    {
        if ($this->id !== null) {
            $node = $this->getResourceNode();
            if ($node->resource === $resource) {
                return $node;
            }
        }
        $node = $this->getCollectionNode();
        if ($node->resource !== $resource) {
            throw new LogicException("Schema of the address leads to {$node->resource}, not to {$resource}");
        }

        return $node;
    }

    /**
     * Предки узла адреса от БЛИЖАЙШЕГО (родителя) к дальнему; пусто, когда запрошен корень схемы.
     *
     * @param Schema $node узел адреса этой схемы: результат `getResourceNode()`, `getCollectionNode()` или `getNode()`
     * @return list<SchemaLink>
     * @throws LogicException узел не лежит на адресе или шаг адреса нарушает правила
     */
    public function getLinks(self $node): array
    {
        $links = [];
        $current = $this;
        while ($current !== $node) {
            if ($current->id === null || \count($current->relationships) !== 1) {
                throw new LogicException("Schema: {$node->resource} is not a node of the address");
            }
            $name = array_key_first($current->relationships);
            $child = $current->relationships[$name];
            $relationship = $current->resource::getRelationship($name);
            if ($relationship === null || $relationship->relation[0] !== $current->resource::getPrimaryKeyColumnName()) {
                throw new LogicException("Schema: {$current->resource}::{$name} is not an owner-side relationship, it can not be a step of the address");
            }
            if (ModelTree::of($current->resource)->isForeignData() || ModelTree::of($child->resource)->isForeignData()) {
                throw new LogicException(
                    "Schema: {$current->resource} → {$child->resource}: an ancestor is checked by SQL, with a foreign data source the "
                    . 'route arguments go to the source as is — describe the address without the ancestor',
                );
            }
            // От ближайшего: каждый следующий (более близкий) предок встаёт перед уже собранными
            array_unshift($links, new SchemaLink(
                resource: $current->resource,
                id: $current->id,
                name: $name,
                key: $relationship->relation[0],
                column: $relationship->relation[1],
            ));
            $current = $child;
        }

        return $links;
    }

    /**
     * Идентификатор из адреса: строка → целое. Неканоническая запись — ресурса с таким адресом нет.
     *
     * @param class-string<AbstractResource> $resource
     * @throws ResourceNotFoundException 404
     */
    public static function getCanonicalId(string $resource, string $id): int
    {
        if (!self::isCanonicalId(id: $id)) {
            throw new ResourceNotFoundException(
                type: $resource::getType(),
                parameter: 'id',
                value: $id,
            );
        }

        return (int) $id;
    }

    /**
     * id в канонической записи: строка цифр без ведущих нулей, не больше `PHP_INT_MAX`. Дальше id становится целым,
     * и без этого у одной строки базы было бы много записей: `"1"` и `"001"` — разные строки, но один ресурс, а
     * число длиннее 64 бит при приведении становится `PHP_INT_MAX` и адресует ресурс с этим id.
     */
    public static function isCanonicalId(string $id): bool
    {
        return ctype_digit($id) && (string) (int) $id === $id;
    }

    /**
     * Каждое имя в схеме — связь, объявленная ресурсом узла, а ресурс узла ниже — её цель.
     */
    private static function validate(self $node): void
    {
        foreach ($node->relationships as $name => $child) {
            $relationship = $node->resource::getRelationship((string) $name);
            if ($relationship === null) {
                throw new LogicException("Schema names the relationship {$name}, {$node->resource} does not declare it");
            }
            if ($relationship->resource !== $child->resource) {
                throw new LogicException("Schema of {$node->resource}::{$name} must describe {$relationship->resource}, {$child->resource} given");
            }
            self::validate(node: $child);
        }
    }
}
