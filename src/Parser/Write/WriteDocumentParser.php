<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\AttributeObjectBuilder;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * Один парсер для POST, PATCH и DELETE: документ → дерево операций (`WriteOperation`). POST — частный случай PATCH:
 * корень новый, у его потомков только `lid` (существующих детей у нового ресурса нет), пометок `meta.op` нет, полной
 * замены нет. Все ошибки клиента при разборе бросаются только здесь; дальше дерево операций считается корректным.
 *
 * Формат документа — JSON:API с двумя дополнениями: новые связанные ресурсы лежат в `included` и названы `lid`
 * (sideposting), а операция над элементом связи to-many — в `meta.op` идентификатора (`add`, `update`, `remove`;
 * правила — в докблоке `RelationshipOperation`). Список to-many без единой пометки — стандартная полная замена
 * JSON:API; хоть одна пометка — частичное изменение. Связь to-one по владению — без `meta.op`, по форме: `{lid}` +
 * included — замена, `{id}` + included — изменение, `{id}` — проверка, `null` — удаление текущего.
 *
 * Поток: документ + класс ресурса точки входа (+ id из маршрута у PATCH) → корни дерева операций. Ресурс с данными —
 * `InsertOperation` или `UpdateOperation` (атрибуты, связи по внешнему ключу `references`, связи по владению
 * `relationships`); идентификатор без ресурса — `KeepOperation` или `DeleteOperation`; связь по владению —
 * `RelationshipOperation` (to-one — тот же список из одной операции или пустой), дети уже в порядке выполнения
 * (удаления, оставленные и изменённые, вставки). Объекты документа, `included`, `lid` как ключ поиска и пометка
 * `meta.op` дальше разбора не идут; место в документе (JSON Pointer) разбор знает сам и в дерево не кладёт.
 *
 * Три входа, общее ядро (`included`, `lid`, атрибуты, связи):
 *  - `insert()` — POST: `data` — ресурс или список ресурсов, каждый — новый корень (`InsertOperation`, метод `INSERT` в
 *    `AbstractResource::getMethods()`, иначе 403): `type` — ресурс точки входа (иначе 409), `id` нет (клиентский id не поддерживается — 403), `lid` не
 *    обязателен; возвращает список корней. Ответ: один ресурс — `201` + `Location` + `{data: {type, id}}`; список —
 *    `201` без `Location`, `data` — идентификаторы в порядке запроса. Вложенный маршрут
 *    (`POST /certificates/1/domains`) — не дело парсера: родитель — `EntityRouteParentNode` плана, id — у исполнителя
 *    (`EntityRouteParentWriter`);
 *  - `update()` — PATCH: `data` — один ресурс, `type` и `id` совпадают с маршрутом (иначе 409); `UpdateOperation`;
 *    id маршрута не в канонической записи — `ResourceNotFoundException`;
 *  - `delete()` — DELETE: документа нет, корень — `DeleteOperation`, у ресурса разрешён метод `DELETE` (иначе 403); ответ `204`,
 *    ресурса нет — 404 при выполнении (`WriteNotFoundException`), id не в канонической записи — `ResourceNotFoundException`.
 *
 * Проверяет весь документ до первого запроса: сам документ — объект (тело `"text"`, `2`, `null` — 400 с указателем
 * `""` на корень, вызывающий передаёт результат `json_decode()` как есть); форма `attributes`/`relationships` (объекты), атрибут известен,
 * не первичный ключ, не `mode` READ, `null` только у `nullable`; связь известна и у неё есть `data`; по внешнему
 * ключу — `{type, id}` нужного типа или null; по владению — to-many (список) и to-one (ресурс или null); тип и
 * `meta.op` элементов; методы ресурсов (`AbstractResource::getMethods()`, 403): вставка — `INSERT`, изменение (корень PATCH, ребёнок `{id}` +
 * included; изменение связи по внешнему ключу — изменение владельца) — `UPDATE`, удаление, полная замена to-many
 * и замена to-one (`lid`, `null`) — `DELETE` у цели (по форме документа); у нового ресурса — только новые дети;
 * повторы; каждый ресурс `included` использован ровно один раз (дерево, циклов нет); обязательные атрибуты и связи
 * каждого ресурса по его операции (`required` — маска `AbstractResource::INSERT`/`UPDATE`, см. `checkRequired()`). Ошибки —
 * `InvalidDocumentException` 400/403/409 с JSON Pointer.
 *
 * Правило области запроса: создаются только корень и его потомки по владению; связи по внешнему ключу — только на
 * существующие ресурсы (`{type, id}`). Перенос существующего ребёнка к другому родителю не поддерживается.
 *
 * Строгость, которая защищает данные (враждебные запросы 2026-11-28):
 *  - любой id — в канонической записи (`isCanonicalId()`): строка цифр без ведущих нулей, не больше
 *    `PHP_INT_MAX`. Дальше id становится целым, и без проверки `" 1"`, `"1.0"`, `"1 OR 1=1"`, `"01"` адресовали бы
 *    ресурс 1, а число длиннее 64 бит — ресурс с id `PHP_INT_MAX`; `"1"` и `"001"` в одном документе были бы
 *    разными ключами одного ресурса, и проверка повторов обходилась бы. id корня PATCH и DELETE (из маршрута) —
 *    `ResourceNotFoundException` (404), id в документе (идентификатор связи, цель внешнего ключа) — 400;
 *  - `lid` — непустая строка (400) везде, где он назван: у корня, в `included`, в идентификаторе связи; список
 *    или объект на его месте в ключ не превратить;
 *  - пометка элемента связи (`getMarker()`): `meta` — объект, `op` — `add`, `update` или `remove`; кривая пометка
 *    (`meta` строкой, `op: null`) — 400, а не «пометки нет»: иначе список молча стал бы полной заменой;
 *  - значение атрибута — скаляр или `null` (400), если его раскладывает по колонкам движок. Составное значение
 *    (список, объект) принимается только у ресурса со своим кодом для этой операции: `DeserializeInterface`, а при
 *    вставке и изменении — `InsertInterface` и `UpdateInterface` соответственно, — и у атрибута типа `json`.
 *
 * Класс значения: если у атрибута объявлен `class` (`#[ResourceAttribute(…, class: VinAttribute::class)]`),
 * парсер строит из присланного значения объект этого класса (`Resource\AttributeObjectBuilder`: значение
 * приводится по типу атрибута, правило — в конструкторе класса) и кладёт его в `AttributeValues` операции
 * (`getObject()`). Значение, которое класс не принял, — 400 с указателем на атрибут, как любая ошибка разбора.
 * Для `null` объект не строится.
 *
 * Не проверяет: типы скалярных значений атрибутов (строка в числовой колонке — ошибка базы); размер документа; то,
 * что цель связи по внешнему ключу «своя» (ресурс можно связать с целью другого владельца — это правило
 * приложения). Три вещи знает только база, и они становятся `Executor\Exception\WriteConstraintException` при
 * выполнении: атрибут без `required`, которому база значения не даст (`NOT NULL` без значения по умолчанию, 400),
 * существование цели связи по внешнему ключу (404), занятость уникального значения (409).
 *
 * Парсер хранит индекс `included` текущего документа: один вызов — один документ, для следующего документа можно
 * вызвать снова (индекс сбрасывается).
 */
final class WriteDocumentParser
{
    /** @var array<string, array{resource: array, pointer: string}> "type:id" или "type:lid" → ресурс из included */
    private array $included = [];

    /** @var array<string, true> использованные ресурсы included */
    private array $used = [];

    /**
     * POST: каждый элемент `data` (ресурс или непустой список ресурсов) — новый корень. У корня нет `id` (403),
     * `lid` не обязателен, `type` — ресурс точки входа (409). Колонку связи вложенного маршрута
     * (`POST /certificates/1/domains`) парсер не знает: это путь у планировщика (`EntityRouteParentNode`) и аргументы маршрута у сборщика.
     *
     * @param mixed                  $document тело запроса после `json_decode(…, true)`; не объект — 400
     * @param class-string<AbstractResource> $resource ресурс точки входа (`POST /certificates` → CertificateResource)
     * @return list<InsertOperation> корни дерева операций в порядке `data`
     * @throws InvalidDocumentException
     */
    public function insert(mixed $document, string $resource): array
    {
        self::checkDocument(document: $document);
        $data = $document['data'] ?? null;
        if (!is_array($data) || $data === []) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: '/data',
                detail: 'data must be a resource or a non-empty list of resources',
            );
        }
        $items = array_is_list($data) ? $data : [$data];
        $pointers = ['/data'];
        if (array_is_list($data)) {
            $pointers = array_map(static fn(int $index): string => "/data/{$index}", array_keys($data));
        }

        $root_keys = [];
        foreach ($items as $index => $item) {
            $pointer = $pointers[$index];
            self::rootType(item: $item, resource: $resource, pointer: $pointer);
            if (isset($item['id'])) {
                throw new InvalidDocumentException(
                    status: '403',
                    pointer: "{$pointer}/id",
                    detail: 'client-generated ids are not supported',
                );
            }
            if (!isset($item['lid'])) {
                continue;
            }
            if (!is_string($item['lid']) || $item['lid'] === '') {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/lid",
                    detail: 'lid must be a non-empty string',
                );
            }
            $key = "{$resource::getType()}:lid:{$item['lid']}";
            if (isset($root_keys[$key])) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $pointer,
                    detail: "duplicate resource {$key}",
                );
            }
            $root_keys[$key] = true;
        }
        $this->index(document: $document, root_keys: $root_keys);

        $roots = array_map(
            fn(int $index): InsertOperation => $this->getInsertOperation(
                item: $items[$index],
                class: $resource,
                pointer: $pointers[$index],
            ),
            array_keys($items),
        );
        $this->checkUsed();

        return $roots;
    }

    /**
     * DELETE `/certificates/{id}`: тела нет (документ JSON:API у DELETE не передаётся) — только проверка метода и
     * корень `DeleteOperation`. У ресурса нет `DELETE` в `getMethods()` — 403 без указателя (документа нет); id не в
     * канонической записи (`isCanonicalId()`) — `ResourceNotFoundException` (такого ресурса быть не может). Что удаляется вместе с ресурсом, решает база
     * (каскад, см. `DeleteEntityWriter`); `getMethods()` потомков не проверяется.
     *
     * @param class-string<AbstractResource> $resource ресурс точки входа
     * @param string                 $id       id из маршрута
     * @throws InvalidDocumentException
     * @throws ResourceNotFoundException
     */
    public function delete(string $resource, string $id): DeleteOperation
    {
        if (!self::isCanonicalId(id: $id)) {
            throw new ResourceNotFoundException(
                type: $resource::getType(),
                parameter: 'id',
                value: $id,
            );
        }
        if (!$resource::isMethodAllowed(AbstractResource::DELETE)) {
            throw new InvalidDocumentException(
                status: '403',
                pointer: null,
                detail: "resource {$resource::getType()} can not be deleted",
            );
        }

        return new DeleteOperation(
            resource: $resource,
            identity: new PersistentIdentity(
                id: (int) $id,
            ),
        );
    }

    /**
     * PATCH: `data` — один существующий ресурс точки входа; `type` и `id` совпадают с маршрутом (409). id маршрута не
     * в канонической записи (`isCanonicalId()`) — `ResourceNotFoundException` (такого ресурса быть не может), как у
     * `delete()`.
     *
     * @param mixed                  $document тело запроса после `json_decode(…, true)`; не объект — 400
     * @param class-string<AbstractResource> $resource ресурс точки входа (`PATCH /certificates/{id}` → CertificateResource)
     * @param string                 $id       id из маршрута
     * @throws InvalidDocumentException
     * @throws ResourceNotFoundException
     */
    public function update(mixed $document, string $resource, string $id): UpdateOperation
    {
        self::checkDocument(document: $document);
        // id из маршрута дальше становится целым: без проверки `" 1"`, `"1.0"`, `"1 OR 1=1"` и `"01"` адресовали бы ресурс 1
        if (!self::isCanonicalId(id: $id)) {
            throw new ResourceNotFoundException(
                type: $resource::getType(),
                parameter: 'id',
                value: $id,
            );
        }
        $data = $document['data'] ?? null;
        if (!is_array($data) || $data === [] || array_is_list($data)) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: '/data',
                detail: 'data must be a single resource object',
            );
        }
        self::rootType(item: $data, resource: $resource, pointer: '/data');
        if (($data['id'] ?? null) !== $id) {
            throw new InvalidDocumentException(
                status: '409',
                pointer: '/data/id',
                detail: "id must be {$id}, as in the URL",
            );
        }
        $this->index(document: $document, root_keys: ["{$resource::getType()}:id:{$id}" => true]);

        $root = $this->getUpdateOperation(item: $data, class: $resource, pointer: '/data');
        $this->checkUsed();

        return $root;
    }

    /**
     * @param class-string<AbstractResource> $resource
     */
    private static function rootType(mixed $item, string $resource, string $pointer): void
    {
        if (!is_array($item) || ($item['type'] ?? null) !== $resource::getType()) {
            throw new InvalidDocumentException(
                status: '409',
                pointer: "{$pointer}/type",
                detail: "type must be {$resource::getType()}",
            );
        }
    }

    /**
     * Индекс `included` по "type:id:<id>" / "type:lid:<lid>"; повтор (в том числе с корнем) — 400.
     *
     * @param array<string, true> $root_keys ключи корней
     */
    private function index(array $document, array $root_keys): void
    {
        $this->included = [];
        $this->used = [];
        $included = $document['included'] ?? [];
        if (!is_array($included) || !array_is_list($included)) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: '/included',
                detail: 'included must be a list of resources',
            );
        }
        foreach ($included as $index => $item) {
            $pointer = "/included/{$index}";
            $key = self::getIdentity(item: $item, pointer: $pointer);
            if (isset($this->included[$key]) || isset($root_keys[$key])) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $pointer,
                    detail: "duplicate resource {$key}",
                );
            }
            $this->included[$key] = ['resource' => $item, 'pointer' => $pointer];
        }
    }

    /**
     * Отмечает ресурс `included` использованным. Вторая ссылка на тот же ресурс (из другой связи или от другого
     * родителя) — 400: иначе ресурс получил бы двух родителей и был бы записан дважды.
     *
     * @param string $pointer место ссылки в документе
     */
    private function markUsed(string $key, string $pointer): void
    {
        if (isset($this->used[$key])) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: $pointer,
                detail: "resource {$key} is linked more than once",
            );
        }
        $this->used[$key] = true;
    }

    /**
     * Каждый ресурс `included` использован (достижим из `data`).
     */
    private function checkUsed(): void
    {
        foreach ($this->included as $key => $item) {
            if (!isset($this->used[$key])) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $item['pointer'],
                    detail: "resource {$key} is not referenced from data",
                );
            }
        }
    }

    /**
     * Новый ресурс места `$class` (корень POST или ресурс `included` с `lid`) → `InsertOperation`. У ресурса нет
     * `INSERT` в `getMethods()` — 403.
     *
     * @param class-string<AbstractResource> $class
     */
    private function getInsertOperation(array $item, string $class, string $pointer): InsertOperation
    {
        self::type(item: $item, class: $class, pointer: $pointer);
        if (!$class::isMethodAllowed(AbstractResource::INSERT)) {
            throw new InvalidDocumentException(
                status: '403',
                pointer: $pointer,
                detail: "resource {$class::getType()} can not be created",
            );
        }
        $content = $this->getContent(item: $item, class: $class, pointer: $pointer, owner_is_new: true);

        return new InsertOperation(
            resource: $class,
            identity: isset($item['lid'])
                ? new LocalIdentity(
                    lid: (string) $item['lid'],
                )
                : null,
            attributes: new AttributeValues(
                values: $content['attributes'],
                objects: $content['objects'],
            ),
            references: new ReferenceValues(
                values: $content['references'],
            ),
            relationships: $content['relationships'],
        );
    }

    /**
     * Существующий ресурс места `$class` (корень PATCH или ресурс `included` с `id`) → `UpdateOperation`. У ресурса нет
     * `UPDATE` в `getMethods()` — 403, даже если меняются только связи.
     *
     * @param class-string<AbstractResource> $class
     */
    private function getUpdateOperation(array $item, string $class, string $pointer): UpdateOperation
    {
        self::type(item: $item, class: $class, pointer: $pointer);
        if (!$class::isMethodAllowed(AbstractResource::UPDATE)) {
            throw new InvalidDocumentException(
                status: '403',
                pointer: $pointer,
                detail: "resource {$class::getType()} can not be changed",
            );
        }
        $content = $this->getContent(item: $item, class: $class, pointer: $pointer, owner_is_new: false);

        return new UpdateOperation(
            resource: $class,
            identity: new PersistentIdentity(
                id: (int) $item['id'],
            ),
            attributes: new AttributeValues(
                values: $content['attributes'],
                objects: $content['objects'],
            ),
            references: new ReferenceValues(
                values: $content['references'],
            ),
            relationships: $content['relationships'],
        );
    }

    /**
     * @param class-string<AbstractResource> $class
     */
    private static function type(array $item, string $class, string $pointer): void
    {
        if (($item['type'] ?? null) !== $class::getType()) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/type",
                detail: "type must be {$class::getType()}",
            );
        }
    }

    /**
     * Данные ресурса места `$class`: присланные атрибуты, связи по внешнему ключу и разобранные связи по владению.
     *
     * @param class-string<AbstractResource> $class
     * @param bool                   $owner_is_new ресурс вставляется: у его связей только новые дети и нет замены
     * @return array{
     *     attributes: array<string, mixed>,
     *     objects: array<string, object>,
     *     references: array<string, PersistentIdentity|null>,
     *     relationships: array<string, RelationshipOperation>,
     * }
     */
    private function getContent(array $item, string $class, string $pointer, bool $owner_is_new): array
    {
        foreach (['attributes', 'relationships'] as $member) {
            $value = $item[$member] ?? [];
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/{$member}",
                    detail: "{$member} must be an object",
                );
            }
        }

        /** @var array<string, mixed> $attributes */
        $attributes = $item['attributes'] ?? [];
        // Значения атрибутов разбирает сам ресурс: `deserialize()` или своя запись этой операции
        $own_values = is_a($class, DeserializeInterface::class, true)
            || is_a($class, $owner_is_new ? InsertInterface::class : UpdateInterface::class, true);
        $objects = [];
        foreach (array_keys($attributes) as $name) {
            if ($class::getAttribute($name) === null) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/attributes/{$name}",
                    detail: "unknown attribute {$name} of {$class::getType()}",
                );
            }
            $read_only = (($class::getAttribute($name)?->mode ?? AbstractResource::READ_WRITE) & AbstractResource::WRITE) === 0;
            if ($name === $class::getPrimaryAttribute() || $read_only) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/attributes/{$name}",
                    detail: "attribute {$name} is read-only",
                );
            }
            // Значение раскладывает по колонкам движок — оно обязано быть скаляром: массив дошёл бы до базы строкой
            // `Array`. Составное значение принимает только ресурс со своим кодом для этой операции и атрибут типа
            // `json`: его движок пишет в колонку текстом JSON
            $is_json = $class::getAttributeType($name) === AbstractResource::JSON;
            if (!is_scalar($attributes[$name]) && $attributes[$name] !== null && !$own_values && !$is_json) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/attributes/{$name}",
                    detail: "attribute {$name} must be a string, a number, a boolean or null",
                );
            }
            if ($attributes[$name] === null && !($class::getAttribute($name)?->nullable ?? false)) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/attributes/{$name}",
                    detail: "{$name} can not be null",
                );
            }
            // У колонки атрибута объявлен класс значения: объект строится здесь — правило значения проверяется
            // до первого запроса, отказ получает указатель на атрибут
            if ($attributes[$name] !== null) {
                try {
                    $object = AttributeObjectBuilder::build(resource: $class, name: $name, value: $attributes[$name]);
                } catch (InvalidAttributeException $exception) {
                    throw new InvalidDocumentException(
                        status: '400',
                        pointer: "{$pointer}/attributes/{$name}",
                        detail: $exception->getMessage(),
                    );
                }
                if ($object !== null) {
                    $objects[$name] = $object;
                }
            }
        }

        $references = [];
        $relationships = [];
        /** @var array<string, mixed> $sent */
        $sent = $item['relationships'] ?? [];
        foreach ($sent as $name => $value) {
            $name = (string) $name;
            $relationship_pointer = "{$pointer}/relationships/{$name}";
            $relationship = $class::getRelationship($name);
            if ($relationship === null) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $relationship_pointer,
                    detail: "unknown relationship {$name} of {$class::getType()}",
                );
            }
            if (!is_array($value) || !array_key_exists('data', $value)) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $relationship_pointer,
                    detail: 'data is required',
                );
            }
            $owner_side = $relationship->relation[0] === $class::getPrimaryKeyColumnName();
            if ($class::getForeignRelationship($name) !== null) {
                $references[$name] = self::getReference(
                    name: $name,
                    target: $relationship->resource,
                    value: $value['data'],
                    pointer: $relationship_pointer,
                );
            } elseif ($relationship instanceof OneToMany && $owner_side) {
                $relationships[$name] = $this->getChildren(
                    target: $relationship->resource,
                    value: $value,
                    pointer: $relationship_pointer,
                    parent_is_new: $owner_is_new,
                );
            } elseif ($relationship instanceof OneToOne && $owner_side) {
                $relationships[$name] = $this->getChild(
                    target: $relationship->resource,
                    value: $value,
                    pointer: $relationship_pointer,
                    parent_is_new: $owner_is_new,
                );
            } else {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $relationship_pointer,
                    detail: "{$name} can not be changed here",
                );
            }
        }

        self::checkRequired(
            item: $item,
            class: $class,
            pointer: $pointer,
            method: $owner_is_new ? AbstractResource::INSERT : AbstractResource::UPDATE,
            attributes: $attributes,
            references: $references,
            relationships: $relationships,
        );

        return ['attributes' => $attributes, 'objects' => $objects, 'references' => $references, 'relationships' => $relationships];
    }

    /**
     * Обязательные атрибуты и связи ресурса для операции `$method` (`AbstractResource::INSERT` — ресурс вставляется,
     * `AbstractResource::UPDATE` — изменяется): маска `required` атрибута (`AbstractResource::getAttributes()`) и связи
     * (`Resource\Relationship::$required`).
     *
     * Атрибут должен быть в документе. У нового ресурса (`INSERT`) это должно быть значение: `null` отклоняется, даже
     * если атрибут `nullable`; у изменяемого (`UPDATE`) можно ли прислать `null`, решает `nullable` (проверено выше) —
     * так атрибут, обязательный при вставке, потом можно обнулить. Связь должна
     * быть прислана непустой: по внешнему ключу — не `null`; по владению — хотя бы один ребёнок, который останется
     * после запроса (удаляемые `meta.op: remove` не в счёт). Проверка по форме документа, без запросов в базу;
     * указатель ошибки — на ближайший существующий член документа.
     *
     * @param class-string<AbstractResource>                   $class
     * @param array<string, mixed>                     $attributes
     * @param array<string, PersistentIdentity|null>   $references
     * @param array<string, RelationshipOperation>     $relationships
     * @throws InvalidDocumentException
     */
    private static function checkRequired(
        array $item,
        string $class,
        string $pointer,
        int $method,
        array $attributes,
        array $references,
        array $relationships,
    ): void {
        foreach ($class::getAttributeMap() as $name => $attribute) {
            if (($attribute->required & $method) === 0) {
                continue;
            }
            if (!array_key_exists($name, $attributes)) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: isset($item['attributes']) ? "{$pointer}/attributes" : $pointer,
                    detail: "attribute {$name} of {$class::getType()} is required",
                );
            }
            // У нового ресурса обязательный атрибут — это значение: `null` не годится, даже если атрибут `nullable`
            if ($method === AbstractResource::INSERT && $attributes[$name] === null) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/attributes/{$name}",
                    detail: "attribute {$name} of {$class::getType()} is required and can not be null",
                );
            }
        }
        foreach ($class::getRelationships() as $name => $relationship) {
            $name = (string) $name;
            if (($relationship->required & $method) === 0) {
                continue;
            }
            if (!array_key_exists($name, $references) && !isset($relationships[$name])) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: isset($item['relationships']) ? "{$pointer}/relationships" : $pointer,
                    detail: "relationship {$name} of {$class::getType()} is required",
                );
            }
            $remaining = array_filter(
                ($relationships[$name] ?? null)?->children ?? [],
                static fn(WriteOperation $child): bool => !$child instanceof DeleteOperation,
            );
            if (array_key_exists($name, $references) ? $references[$name] === null : $remaining === []) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/relationships/{$name}/data",
                    detail: "relationship {$name} of {$class::getType()} is required and can not be empty",
                );
            }
        }
    }

    /**
     * Связь по внешнему ключу: `{type, id}` нужного типа → цель, `null` → null (без связи). `lid` недопустим: цель —
     * только существующий ресурс.
     *
     * @param class-string<AbstractResource> $target
     */
    private static function getReference(string $name, string $target, mixed $value, string $pointer): ?PersistentIdentity
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || ($value['type'] ?? null) !== $target::getType()) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/data/type",
                detail: "type must be {$target::getType()}",
            );
        }
        $id = $value['id'] ?? null;
        if (isset($value['lid']) || !is_string($id) || !self::isCanonicalId(id: $id)) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/data",
                detail: "{$name} refers to an existing resource: {type, id} or null",
            );
        }

        return new PersistentIdentity(
            id: (int) $id,
        );
    }

    /**
     * Список связи по владению → операции над детьми в порядке выполнения и признак полной замены. Правила — в
     * докблоке `RelationshipOperation`.
     *
     * @param class-string<AbstractResource> $target
     */
    private function getChildren(string $target, mixed $value, string $pointer, bool $parent_is_new): RelationshipOperation
    {
        $identifiers = is_array($value) ? ($value['data'] ?? null) : null;
        if (!is_array($identifiers) || !array_is_list($identifiers)) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/data",
                detail: 'expected a list of resource identifiers',
            );
        }
        // Пометки разбираются до решения «полная замена или частичное изменение»: кривая пометка — ошибка, а не
        // «пометки нет» (иначе список молча стал бы полной заменой и удалил неназванных детей)
        $markers = array_map(
            static fn(mixed $identifier, int $position): ?string => self::getMarker(
                identifier: $identifier,
                pointer: "{$pointer}/data/{$position}",
            ),
            $identifiers,
            array_keys($identifiers),
        );
        $marked = array_filter($markers, static fn(?string $marker): bool => $marker !== null);
        if ($marked === [] && !$parent_is_new) {
            self::deletable(
                target: $target,
                pointer: "{$pointer}/data",
                detail: "a list without meta.op replaces the relationship and deletes unlisted {$target::getType()}, "
                    . 'which can not be deleted: mark elements with meta.op for a partial change',
            );
        }

        $children = [];
        $seen = [];
        foreach ($identifiers as $position => $identifier) {
            $identifier_pointer = "{$pointer}/data/{$position}";
            $key = self::getIdentity(item: $identifier, pointer: $identifier_pointer);
            if (($identifier['type'] ?? null) !== $target::getType()) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$identifier_pointer}/type",
                    detail: "type must be {$target::getType()}",
                );
            }
            if (isset($seen[$key])) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $identifier_pointer,
                    detail: "{$key} is listed twice",
                );
            }
            $seen[$key] = true;
            $marker = $markers[$position];
            $included = $this->included[$key] ?? null;

            // Новый ребёнок: только с ресурсом в included
            if (isset($identifier['lid'])) {
                if ($marker !== null && $marker !== 'add') {
                    throw new InvalidDocumentException(
                        status: '400',
                        pointer: "{$identifier_pointer}/meta/op",
                        detail: 'a resource with lid can only be added',
                    );
                }
                if ($included === null) {
                    throw new InvalidDocumentException(
                        status: '400',
                        pointer: $identifier_pointer,
                        detail: "{$key} is not in included",
                    );
                }
                $this->markUsed(key: $key, pointer: $identifier_pointer);
                $children[] = $this->getInsertOperation(
                    item: $included['resource'],
                    class: $target,
                    pointer: $included['pointer'],
                );
                continue;
            }

            // Существующий ребёнок: у нового родителя их нет
            if ($parent_is_new) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $identifier_pointer,
                    detail: 'a new resource has no existing children: use lid',
                );
            }
            if ($marker === 'add') {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$identifier_pointer}/meta/op",
                    detail: 'moving an existing resource to another parent is not supported',
                );
            }
            $identity = new PersistentIdentity(
                id: (int) $identifier['id'],
            );
            if ($marker === 'remove') {
                self::deletable(
                    target: $target,
                    pointer: $identifier_pointer,
                    detail: "{$target::getType()} can not be deleted",
                );
                if ($included !== null) {
                    throw new InvalidDocumentException(
                        status: '400',
                        pointer: $included['pointer'],
                        detail: "{$key} is removed, it can not be in included",
                    );
                }
                $children[] = new DeleteOperation(
                    resource: $target,
                    identity: $identity,
                );
                continue;
            }
            if ($included !== null) {
                $this->markUsed(key: $key, pointer: $identifier_pointer);
                $children[] = $this->getUpdateOperation(
                    item: $included['resource'],
                    class: $target,
                    pointer: $included['pointer'],
                );
                continue;
            }
            if ($marker === 'update') {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $identifier_pointer,
                    detail: "update needs {$key} in included",
                );
            }
            $children[] = new KeepOperation(
                resource: $target,
                identity: $identity,
            );
        }

        usort(
            $children,
            static fn(WriteOperation $left, WriteOperation $right): int => self::getOrder(operation: $left)
                <=> self::getOrder(operation: $right),
        );

        return new RelationshipOperation(
            replace: $marked === [] && !$parent_is_new,
            children: $children,
        );
    }

    /**
     * Место операции в порядке выполнения внутри связи: удаления, затем оставленные и изменённые, затем вставки.
     */
    private static function getOrder(WriteOperation $operation): int
    {
        if ($operation instanceof DeleteOperation) {
            return 0;
        }
        if ($operation instanceof InsertOperation) {
            return 2;
        }

        return 1;
    }

    /**
     * Связь to-one по владению (`delivery`) → операция над ребёнком (список из одной или пустой) и признак замены.
     * `meta.op` не нужен, операцию даёт форма:
     *
     *     {type, lid} + ресурс в included   замена: текущий ребёнок удаляется, новый вставляется (InsertOperation)
     *     {type, id}  + ресурс в included   UpdateOperation текущего ребёнка (чужой — 404)
     *     {type, id}                        KeepOperation: только проверка, что это текущий ребёнок
     *     null                              замена без нового: текущий ребёнок удаляется (его нет — не ошибка)
     *
     * У нового родителя: `{lid}` — вставка, `null` — ничего, `{id}` — 400. Замена исполняется тем же
     * `EntityReplaceWriter`, что и полная замена to-many: `DELETE … WHERE <колонка связи> = родитель` без названных id,
     * потом вставка (`WriteJoinWriter`).
     *
     * @param class-string<AbstractResource> $target
     */
    private function getChild(string $target, mixed $value, string $pointer, bool $parent_is_new): RelationshipOperation
    {
        $is_list = is_array($value) && is_array($value['data'] ?? null) && array_is_list($value['data']);
        if (!is_array($value) || !array_key_exists('data', $value) || ($is_list && $value['data'] !== [])) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/data",
                detail: 'expected a resource identifier or null',
            );
        }
        $identifier = $value['data'];
        $identifier_pointer = "{$pointer}/data";
        if ($identifier === null || $identifier === []) {
            if (!$parent_is_new) {
                self::deletable(
                    target: $target,
                    pointer: $identifier_pointer,
                    detail: "null deletes the current {$target::getType()}, which can not be deleted",
                );
            }

            return new RelationshipOperation(
                replace: !$parent_is_new,
                children: [],
            );
        }
        $key = self::getIdentity(item: $identifier, pointer: $identifier_pointer);
        if (($identifier['type'] ?? null) !== $target::getType()) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$identifier_pointer}/type",
                detail: "type must be {$target::getType()}",
            );
        }
        if (self::getMarker(identifier: $identifier, pointer: $identifier_pointer) !== null) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$identifier_pointer}/meta/op",
                detail: 'a to-one relationship takes no op: lid replaces, id keeps or updates, null removes',
            );
        }
        $included = $this->included[$key] ?? null;

        if (isset($identifier['lid'])) {
            if ($included === null) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: $identifier_pointer,
                    detail: "{$key} is not in included",
                );
            }
            $this->markUsed(key: $key, pointer: $identifier_pointer);
            if (!$parent_is_new) {
                self::deletable(
                    target: $target,
                    pointer: $identifier_pointer,
                    detail: "lid replaces the current {$target::getType()}, which can not be deleted",
                );
            }

            return new RelationshipOperation(
                replace: !$parent_is_new,
                children: [
                    $this->getInsertOperation(
                        item: $included['resource'],
                        class: $target,
                        pointer: $included['pointer'],
                    ),
                ],
            );
        }

        if ($parent_is_new) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: $identifier_pointer,
                detail: 'a new resource has no existing children: use lid',
            );
        }
        if ($included !== null) {
            $this->markUsed(key: $key, pointer: $identifier_pointer);

            return new RelationshipOperation(
                replace: false,
                children: [
                    $this->getUpdateOperation(
                        item: $included['resource'],
                        class: $target,
                        pointer: $included['pointer'],
                    ),
                ],
            );
        }

        return new RelationshipOperation(
            replace: false,
            children: [
                new KeepOperation(
                    resource: $target,
                    identity: new PersistentIdentity(
                        id: (int) $identifier['id'],
                    ),
                ),
            ],
        );
    }

    /**
     * Документ может удалить ресурсы цели связи — у цели должен быть `DELETE` в `getMethods()`, иначе 403.
     *
     * @param class-string<AbstractResource> $target
     */
    private static function deletable(string $target, string $pointer, string $detail): void
    {
        if (!$target::isMethodAllowed(AbstractResource::DELETE)) {
            throw new InvalidDocumentException(
                status: '403',
                pointer: $pointer,
                detail: $detail,
            );
        }
    }

    /**
     * "type:id:<id>" или "type:lid:<lid>"; ровно одно из `id`/`lid`.
     */
    /**
     * Пометка операции у идентификатора элемента связи: `meta.op` — `add`, `update` или `remove`; члена `meta` нет
     * или в нём нет `op` — null (пометки нет). Всё остальное — 400: `meta` не объект, `op` — не одно из трёх значений
     * (в том числе `null`). Строгость здесь защищает данные: список to-many без пометок — полная замена.
     *
     * @return 'add'|'update'|'remove'|null
     * @throws InvalidDocumentException
     */
    private static function getMarker(mixed $identifier, string $pointer): ?string
    {
        if (!is_array($identifier) || !array_key_exists('meta', $identifier)) {
            return null;
        }
        $meta = $identifier['meta'];
        if (!is_array($meta) || ($meta !== [] && array_is_list($meta))) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/meta",
                detail: 'meta must be an object',
            );
        }
        if (!array_key_exists('op', $meta)) {
            return null;
        }
        if (!in_array($meta['op'], ['add', 'update', 'remove'], true)) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/meta/op",
                detail: 'op must be add, update or remove',
            );
        }

        return $meta['op'];
    }

    /**
     * Документ — объект JSON (после `json_decode(…, true)` — массив). Строка, число, `true` или `null` на его месте
     * (тело запроса `"tanks"`, `2`, пустое тело) — 400 с указателем на корень документа, а не `TypeError` у
     * вызывающего. Список и пустой объект проходят дальше и отклоняются проверкой `data`.
     *
     * @psalm-assert array $document
     * @throws InvalidDocumentException
     */
    private static function checkDocument(mixed $document): void
    {
        if (!is_array($document)) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: '',
                detail: 'document must be an object',
            );
        }
    }

    /**
     * Ключ ресурса в документе (`type:id:…` или `type:lid:…`) — по нему ищутся повторы и ресурсы `included`. Ключ
     * сравнивается как строка, поэтому у одного ресурса запись должна быть одна: `id` — каноническая
     * (`isCanonicalId()`), `lid` — непустая строка (список или объект в ключ не превратить).
     *
     * @throws InvalidDocumentException
     */
    private static function getIdentity(mixed $item, string $pointer): string
    {
        if (!is_array($item) || !is_string($item['type'] ?? null) || isset($item['id']) === isset($item['lid'])) {
            throw new InvalidDocumentException(
                status: '400',
                pointer: $pointer,
                detail: 'expected type and exactly one of id, lid',
            );
        }
        if (isset($item['id'])) {
            if (!is_string($item['id']) || !self::isCanonicalId(id: $item['id'])) {
                throw new InvalidDocumentException(
                    status: '400',
                    pointer: "{$pointer}/id",
                    detail: 'id must be a string of digits without leading zeros, not greater than ' . PHP_INT_MAX,
                );
            }

            return "{$item['type']}:id:{$item['id']}";
        }
        if (!is_string($item['lid']) || $item['lid'] === '') {
            throw new InvalidDocumentException(
                status: '400',
                pointer: "{$pointer}/lid",
                detail: 'lid must be a non-empty string',
            );
        }

        return "{$item['type']}:lid:{$item['lid']}";
    }

    /**
     * id в канонической записи: строка цифр без ведущих нулей, не больше `PHP_INT_MAX`. Дальше id становится целым,
     * и без этого у одной строки базы было бы много записей: `"1"` и `"001"` — разные ключи документа, но один
     * ресурс (проверка повторов обходится), а число длиннее 64 бит при приведении становится `PHP_INT_MAX` и
     * адресует ресурс с этим id.
     */
    private static function isCanonicalId(string $id): bool
    {
        return ctype_digit($id) && (string) (int) $id === $id;
    }
}
