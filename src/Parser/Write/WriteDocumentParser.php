<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\AttributeObjectBuilder;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\Relationship;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use LogicException;

/**
 * Общая часть парсеров записи: документ → statement — проверенный запрос клиента в форме движка, дерево операций
 * (`WriteOperation`). Абстрактный: вход у каждого запроса свой — `Parser\Insert\InsertDocumentParser` (POST),
 * `Parser\Update\UpdateDocumentParser` (PATCH), `Parser\Delete\DeleteDocumentParser` (DELETE), у каждого один
 * публичный метод `parse()`. Общего абстрактного `parse()` нет: входы и результаты разные (см. ниже). Здесь — всё,
 * что у них общее: индекс `included`, `lid`, атрибуты, связи, обязательность. POST — частный случай PATCH: корень
 * новый, у его потомков только `lid` (существующих детей у нового ресурса нет), пометок `meta.op` нет, полной
 * замены нет; поэтому PATCH-документ с новыми детьми разбирается тем же кодом, что POST. Все ошибки клиента при
 * разборе бросаются только в парсерах; дальше дерево операций считается корректным.
 *
 * Формат документа — JSON:API с двумя дополнениями: новые связанные ресурсы лежат в `included` и названы `lid`
 * (sideposting), а операция над элементом связи to-many — в `meta.op` идентификатора (`add`, `update`, `remove`;
 * правила — в докблоке `RelationshipOperation`). Список to-many без единой пометки — стандартная полная замена
 * JSON:API; хоть одна пометка — частичное изменение. Связь to-one по владению — без `meta.op`, по форме: `{lid}` +
 * included — замена, `{id}` + included — изменение, `{id}` — проверка, `null` — удаление текущего.
 *
 * Поток: документ + путь маршрута (`Route\RoutePath`; ресурс точки входа — его последнее звено) → корни дерева
 * операций. Ресурс с данными —
 * `InsertOperation` или `UpdateOperation` (атрибуты, связи по внешнему ключу `references`, связи по владению
 * `relationships`); идентификатор без ресурса — `KeepOperation` или `DeleteOperation`; связь по владению —
 * `RelationshipOperation` (to-one — тот же список из одной операции или пустой), дети уже в порядке выполнения
 * (удаления, оставленные и изменённые, вставки). Объекты документа, `included`, `lid` как ключ поиска и пометка
 * `meta.op` дальше разбора не идут; место в документе (JSON Pointer) разбор знает сам и в дерево не кладёт.
 *
 * Три парсера, общее ядро:
 *  - `InsertDocumentParser::parse(document, route)` — путь к коллекции, результат — список `InsertOperation`;
 *  - `UpdateDocumentParser::parse(document, route)` — путь к ресурсу, результат — один `UpdateOperation`;
 *  - `DeleteDocumentParser::parse(route)` — путь к ресурсу, документа нет, результат — один `DeleteOperation`.
 * Что проверяет каждый на своём входе (корень, `type`, `id`, метод ресурса) и какой ответ ждёт клиент — в их
 * докблоках.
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
 * Изменение цели ссылки через владельца (только в изменяемом ресурсе, не в новом): связь по внешнему ключу класса
 * `OneToOne`, цель которой названа `{type, id}` и лежит в `included`, — не ссылка, а изменение цели: в дереве операций
 * она в `relationships` (`UpdateOperation` цели, `replace: false`), в `references` её нет — сама ссылка документом не
 * меняется (`getReferenceUpdate()`). Так `PATCH /accounts/{id}` сохраняет аккаунт и его сотрудника, хотя ключ связи
 * лежит в таблице-посреднике. Что названная цель — цель именно этого ресурса, проверяет исполнение, до первого
 * изменения (`Plan\Update\EntityThrowIfNotRelatedNode`). Без ресурса в `included` это по-прежнему ссылка; связь
 * `ManyToOne` — всегда ссылка (ресурс цели в `included` остаётся неиспользованным, 400): на справочник ссылаются
 * многие. Создать или удалить цель через такую связь нельзя.
 *
 * Строгость, которая защищает данные (враждебные запросы 2026-11-28):
 *  - любой id — в канонической записи (`RouteSegment::isCanonicalId()`): строка цифр без ведущих нулей, не больше
 *    `PHP_INT_MAX`. Дальше id становится целым, и без проверки `" 1"`, `"1.0"`, `"1 OR 1=1"`, `"01"` адресовали бы
 *    ресурс 1, а число длиннее 64 бит — ресурс с id `PHP_INT_MAX`; `"1"` и `"001"` в одном документе были бы
 *    разными ключами одного ресурса, и проверка повторов обходилась бы. id в документе (идентификатор связи, цель
 *    внешнего ключа) — 400; id из адреса проверяет тем же правилом `RouteSegment::ofAddress()` — там это
 *    `ResourceNotFoundException` (404), до парсера;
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
 * Парсер хранит индекс `included` текущего документа: один вызов `parse()` — один документ, для следующего
 * документа можно вызвать снова (индекс сбрасывается в `index()`).
 */
abstract class WriteDocumentParser
{
    /** @var array<string, array{resource: array, pointer: string}> "type:id" или "type:lid" → ресурс из included */
    private array $included = [];

    /** @var array<string, true> использованные ресурсы included */
    private array $used = [];

    /**
     * id ресурса из пути: изменить и удалить можно только ресурс, названный в адресе.
     *
     * @throws LogicException если путь ведёт к коллекции
     */
    protected static function getRouteId(RoutePath $route): int
    {
        return $route->getId()
            ?? throw new LogicException("Route path to the collection of {$route->getResource()} names no resource to update or delete");
    }

    /**
     * @param class-string<AbstractResource> $resource
     */
    protected static function rootType(mixed $item, string $resource, string $pointer): void
    {
        if (!is_array($item) || ($item['type'] ?? null) !== $resource::getType()) {
            throw new InvalidDocumentException(
                detail: "type must be {$resource::getType()}",
                pointer: "{$pointer}/type",
                status: '409',
            );
        }
    }

    /**
     * Индекс `included` по "type:id:<id>" / "type:lid:<lid>"; повтор (в том числе с корнем) — 400.
     *
     * @param array<string, true> $root_keys ключи корней
     */
    protected function index(array $document, array $root_keys): void
    {
        $this->included = [];
        $this->used = [];
        $included = $document['included'] ?? [];
        if (!is_array($included) || !array_is_list($included)) {
            throw new InvalidDocumentException(
                detail: 'included must be a list of resources',
                pointer: '/included',
                status: '400',
            );
        }
        foreach ($included as $index => $item) {
            $pointer = "/included/{$index}";
            $key = self::getIdentity(item: $item, pointer: $pointer);
            if (isset($this->included[$key]) || isset($root_keys[$key])) {
                throw new InvalidDocumentException(
                    detail: "duplicate resource {$key}",
                    pointer: $pointer,
                    status: '400',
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
                detail: "resource {$key} is linked more than once",
                pointer: $pointer,
                status: '400',
            );
        }
        $this->used[$key] = true;
    }

    /**
     * Каждый ресурс `included` использован (достижим из `data`).
     */
    protected function checkUsed(): void
    {
        foreach ($this->included as $key => $item) {
            if (!isset($this->used[$key])) {
                throw new InvalidDocumentException(
                    detail: "resource {$key} is not referenced from data",
                    pointer: $item['pointer'],
                    status: '400',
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
    protected function getInsertOperation(array $item, string $class, string $pointer): InsertOperation
    {
        self::type(item: $item, class: $class, pointer: $pointer);
        if (!$class::isMethodAllowed(AbstractResource::INSERT)) {
            throw new InvalidDocumentException(
                detail: "resource {$class::getType()} can not be created",
                pointer: $pointer,
                status: '403',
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
    protected function getUpdateOperation(array $item, string $class, string $pointer): UpdateOperation
    {
        self::type(item: $item, class: $class, pointer: $pointer);
        if (!$class::isMethodAllowed(AbstractResource::UPDATE)) {
            throw new InvalidDocumentException(
                detail: "resource {$class::getType()} can not be changed",
                pointer: $pointer,
                status: '403',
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
                detail: "type must be {$class::getType()}",
                pointer: "{$pointer}/type",
                status: '400',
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
                    detail: "{$member} must be an object",
                    pointer: "{$pointer}/{$member}",
                    status: '400',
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
                    detail: "unknown attribute {$name} of {$class::getType()}",
                    pointer: "{$pointer}/attributes/{$name}",
                    status: '400',
                );
            }
            $read_only = (($class::getAttribute($name)?->mode ?? AbstractResource::READ_WRITE) & AbstractResource::WRITE) === 0;
            if ($name === $class::getPrimaryAttribute() || $read_only) {
                throw new InvalidDocumentException(
                    detail: "attribute {$name} is read-only",
                    pointer: "{$pointer}/attributes/{$name}",
                    status: '400',
                );
            }
            // Значение раскладывает по колонкам движок — оно обязано быть скаляром: массив дошёл бы до базы строкой
            // `Array`. Составное значение принимает только ресурс со своим кодом для этой операции и атрибут типа
            // `json`: его движок пишет в колонку текстом JSON
            $is_json = $class::getAttributeType($name) === AbstractResource::JSON;
            if (!is_scalar($attributes[$name]) && $attributes[$name] !== null && !$own_values && !$is_json) {
                throw new InvalidDocumentException(
                    detail: "attribute {$name} must be a string, a number, a boolean or null",
                    pointer: "{$pointer}/attributes/{$name}",
                    status: '400',
                );
            }
            if ($attributes[$name] === null && !($class::getAttribute($name)?->nullable ?? false)) {
                throw new InvalidDocumentException(
                    detail: "{$name} can not be null",
                    pointer: "{$pointer}/attributes/{$name}",
                    status: '400',
                );
            }
            // У колонки атрибута объявлен класс значения: объект строится здесь — правило значения проверяется
            // до первого запроса, отказ получает указатель на атрибут
            if ($attributes[$name] !== null) {
                try {
                    $object = AttributeObjectBuilder::build(resource: $class, name: $name, value: $attributes[$name]);
                } catch (InvalidAttributeException $exception) {
                    throw new InvalidDocumentException(
                        detail: $exception->getMessage(),
                        pointer: "{$pointer}/attributes/{$name}",
                        status: '400',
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
                    detail: "unknown relationship {$name} of {$class::getType()}",
                    pointer: $relationship_pointer,
                    status: '400',
                );
            }
            if (!is_array($value) || !array_key_exists('data', $value)) {
                throw new InvalidDocumentException(
                    detail: 'data is required',
                    pointer: $relationship_pointer,
                    status: '400',
                );
            }
            $owner_side = $relationship->relation[0] === $class::getPrimaryKeyColumnName();
            $target_update = $class::getForeignRelationship($name) === null || $owner_is_new
                ? null
                : $this->getReferenceUpdate(class: $class, relationship: $relationship, value: $value['data'], pointer: $relationship_pointer);
            if ($target_update !== null) {
                // Ссылка `OneToOne` с ресурсом цели в included — изменение цели: сама ссылка не записывается
                $relationships[$name] = $target_update;
            } elseif ($class::getForeignRelationship($name) !== null) {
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
                    detail: "{$name} can not be changed here",
                    pointer: $relationship_pointer,
                    status: '400',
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
                    detail: "attribute {$name} of {$class::getType()} is required",
                    pointer: isset($item['attributes']) ? "{$pointer}/attributes" : $pointer,
                    status: '400',
                );
            }
            // У нового ресурса обязательный атрибут — это значение: `null` не годится, даже если атрибут `nullable`
            if ($method === AbstractResource::INSERT && $attributes[$name] === null) {
                throw new InvalidDocumentException(
                    detail: "attribute {$name} of {$class::getType()} is required and can not be null",
                    pointer: "{$pointer}/attributes/{$name}",
                    status: '400',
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
                    detail: "relationship {$name} of {$class::getType()} is required",
                    pointer: isset($item['relationships']) ? "{$pointer}/relationships" : $pointer,
                    status: '400',
                );
            }
            $remaining = array_filter(
                ($relationships[$name] ?? null)?->children ?? [],
                static fn(WriteOperation $child): bool => !$child instanceof DeleteOperation,
            );
            if (array_key_exists($name, $references) ? $references[$name] === null : $remaining === []) {
                throw new InvalidDocumentException(
                    detail: "relationship {$name} of {$class::getType()} is required and can not be empty",
                    pointer: "{$pointer}/relationships/{$name}/data",
                    status: '400',
                );
            }
        }
    }

    /**
     * Связь по внешнему ключу класса `OneToOne`, цель которой названа `{type, id}` и лежит в `included`: документ
     * изменяет цель через её владельца — `UpdateOperation` цели в связи (как у связи по владению), а не ссылка.
     * `null` — это обычная ссылка, её разбирает `getReference()`: нет ресурса в `included`, связь `ManyToOne` (на цель
     * ссылаются многие — изменять её через одного из них нельзя), ресурс места над чужим источником (связь проверяет
     * SQL по его модели), идентификатор не `{type, id}` нужного типа.
     *
     * Что названная цель — цель именно этого ресурса, проверяется при выполнении, до первого изменения
     * (`Executor\Update\EntityThrowIfNotRelatedWriter`). У цели нет `UPDATE` в `getMethods()` — 403.
     *
     * @param class-string<AbstractResource> $class ресурс места — владелец ссылки
     */
    private function getReferenceUpdate(string $class, Relationship $relationship, mixed $value, string $pointer): ?RelationshipOperation
    {
        $target = $relationship->resource;
        if (!$relationship instanceof OneToOne || !is_array($value) || ($value['type'] ?? null) !== $target::getType()) {
            return null;
        }
        $id = $value['id'] ?? null;
        if (isset($value['lid']) || !is_string($id) || !RouteSegment::isCanonicalId(id: $id)) {
            return null;
        }
        $key = "{$target::getType()}:id:{$id}";
        $included = $this->included[$key] ?? null;
        if ($included === null || ModelTree::of($class)->isForeignData()) {
            return null;
        }
        $this->markUsed(key: $key, pointer: "{$pointer}/data");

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
                detail: "type must be {$target::getType()}",
                pointer: "{$pointer}/data/type",
                status: '400',
            );
        }
        $id = $value['id'] ?? null;
        if (isset($value['lid']) || !is_string($id) || !RouteSegment::isCanonicalId(id: $id)) {
            throw new InvalidDocumentException(
                detail: "{$name} refers to an existing resource: {type, id} or null",
                pointer: "{$pointer}/data",
                status: '400',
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
                detail: 'expected a list of resource identifiers',
                pointer: "{$pointer}/data",
                status: '400',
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
                    detail: "type must be {$target::getType()}",
                    pointer: "{$identifier_pointer}/type",
                    status: '400',
                );
            }
            if (isset($seen[$key])) {
                throw new InvalidDocumentException(
                    detail: "{$key} is listed twice",
                    pointer: $identifier_pointer,
                    status: '400',
                );
            }
            $seen[$key] = true;
            $marker = $markers[$position];
            $included = $this->included[$key] ?? null;

            // Новый ребёнок: только с ресурсом в included
            if (isset($identifier['lid'])) {
                if ($marker !== null && $marker !== 'add') {
                    throw new InvalidDocumentException(
                        detail: 'a resource with lid can only be added',
                        pointer: "{$identifier_pointer}/meta/op",
                        status: '400',
                    );
                }
                if ($included === null) {
                    throw new InvalidDocumentException(
                        detail: "{$key} is not in included",
                        pointer: $identifier_pointer,
                        status: '400',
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
                    detail: 'a new resource has no existing children: use lid',
                    pointer: $identifier_pointer,
                    status: '400',
                );
            }
            if ($marker === 'add') {
                throw new InvalidDocumentException(
                    detail: 'moving an existing resource to another parent is not supported',
                    pointer: "{$identifier_pointer}/meta/op",
                    status: '400',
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
                        detail: "{$key} is removed, it can not be in included",
                        pointer: $included['pointer'],
                        status: '400',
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
                    detail: "update needs {$key} in included",
                    pointer: $identifier_pointer,
                    status: '400',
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
                detail: 'expected a resource identifier or null',
                pointer: "{$pointer}/data",
                status: '400',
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
                detail: "type must be {$target::getType()}",
                pointer: "{$identifier_pointer}/type",
                status: '400',
            );
        }
        if (self::getMarker(identifier: $identifier, pointer: $identifier_pointer) !== null) {
            throw new InvalidDocumentException(
                detail: 'a to-one relationship takes no op: lid replaces, id keeps or updates, null removes',
                pointer: "{$identifier_pointer}/meta/op",
                status: '400',
            );
        }
        $included = $this->included[$key] ?? null;

        if (isset($identifier['lid'])) {
            if ($included === null) {
                throw new InvalidDocumentException(
                    detail: "{$key} is not in included",
                    pointer: $identifier_pointer,
                    status: '400',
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
                detail: 'a new resource has no existing children: use lid',
                pointer: $identifier_pointer,
                status: '400',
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
                detail: $detail,
                pointer: $pointer,
                status: '403',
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
                detail: 'meta must be an object',
                pointer: "{$pointer}/meta",
                status: '400',
            );
        }
        if (!array_key_exists('op', $meta)) {
            return null;
        }
        if (!in_array($meta['op'], ['add', 'update', 'remove'], true)) {
            throw new InvalidDocumentException(
                detail: 'op must be add, update or remove',
                pointer: "{$pointer}/meta/op",
                status: '400',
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
    protected static function checkDocument(mixed $document): void
    {
        if (!is_array($document)) {
            throw new InvalidDocumentException(
                detail: 'document must be an object',
                pointer: '',
                status: '400',
            );
        }
    }

    /**
     * Ключ ресурса в документе (`type:id:…` или `type:lid:…`) — по нему ищутся повторы и ресурсы `included`. Ключ
     * сравнивается как строка, поэтому у одного ресурса запись должна быть одна: `id` — каноническая
     * (`RouteSegment::isCanonicalId()`), `lid` — непустая строка (список или объект в ключ не превратить).
     *
     * @throws InvalidDocumentException
     */
    private static function getIdentity(mixed $item, string $pointer): string
    {
        if (!is_array($item) || !is_string($item['type'] ?? null) || isset($item['id']) === isset($item['lid'])) {
            throw new InvalidDocumentException(
                detail: 'expected type and exactly one of id, lid',
                pointer: $pointer,
                status: '400',
            );
        }
        if (isset($item['id'])) {
            if (!is_string($item['id']) || !RouteSegment::isCanonicalId(id: $item['id'])) {
                throw new InvalidDocumentException(
                    detail: 'id must be a string of digits without leading zeros, not greater than ' . PHP_INT_MAX,
                    pointer: "{$pointer}/id",
                    status: '400',
                );
            }

            return "{$item['type']}:id:{$item['id']}";
        }
        if (!is_string($item['lid']) || $item['lid'] === '') {
            throw new InvalidDocumentException(
                detail: 'lid must be a non-empty string',
                pointer: "{$pointer}/lid",
                status: '400',
            );
        }

        return "{$item['type']}:lid:{$item['lid']}";
    }
}
