<?php

/**
 * ПЕРЕНЕСЕНО В `src` (`Schema\Schema`, парсеры записи): дерево из одного класса, правило
 * «неназванной связи на адресе нет», адрес как цепочка узлов с `id`, идентификатор цели ссылки из адреса. Рабочий
 * пример на классах `src` — `example/schema-select.php` и `example/route-select.php`; тесты — `test/Schema/`.
 * ТОЛЬКО ЗДЕСЬ, в `src` этого нет: форму связи задаёт документ (ссылка по внешнему ключу принимает новую цель по
 * `lid` — пункт 29). Отдельная проверка правил приложения `validate()` здесь осталась как история: в `src` правило над
 * несколькими ресурсами проверяет ресурс-владелец в своём `insert()` (`Resource\Exception\InvalidOperationException`).
 * Классы ниже — локальные копии прототипа.
 *
 * ПРОТОТИП (один файл, `src` не тронут, базы нет): схема адреса — описание документа записи на стороне контроллера
 * (пункты 29, 30 и 22 документа с предложениями). `POST` и `PATCH`, только разбор: документ → дерево операций →
 * проверка правил → сценарий приложения. Плана и записи здесь нет.
 *
 * Задача (пункт 30): одним запросом `POST /accounts` заводится аккаунт с логином, его сотрудник и водитель. Сегодня
 * такой документ не разбирается ни от какого корня: что можно прислать, решает описание ресурсов, одно на все адреса.
 *
 * Схема — дерево из ОДНОГО класса `Schema(resource, relationships, id)`: корень и каждый узел ниже — одна и та же
 * схема.
 *
 *     php example/schema-tree.php
 *
 * Узел дерева:
 *  - `resource` — ресурс узла. У корня это ресурс адреса; ниже — ресурс цели связи, он сверяется с описанием связи в
 *    ресурсе (не совпал — `LogicException`, ошибка схемы);
 *  - `relationships` — разрешённые пути дальше: имя связи ресурса узла → схема её цели;
 *  - `id` — идентификатор ресурса узла, который контроллер взял из адреса. Строку из адреса в целое превращает
 *    `getAddressId()` (неканоническая запись — 404). Слой `Route` в этом файле не используется.
 *
 * АДРЕС в схеме работает так же, как работал `RoutePath` (`getAddress()`): узлы с `id` от корня вниз — цепочка
 * предков по связям владения, у каждого ровно одна связь — следующий шаг адреса. Какой узел соответствует `data`
 * документа, говорит операция — у каждой свой разбор:
 *  - `SchemaUpdateDocumentParser` (`PATCH`): `data` — ПОСЛЕДНИЙ узел с `id` в цепочке, как последний сегмент
 *    `RoutePath::ofResource()`; `id` есть у всех узлов адреса. `PATCH /accounts/101` — цепочка из одного корня,
 *    `PATCH /accounts/101/api-keys/5` — аккаунт 101 предок, ключ 5 изменяется. Связи узла `data` — пути документа;
 *  - `SchemaInsertDocumentParser` (`POST`): `data` — первый узел БЕЗ `id`, как последний сегмент
 *    `RoutePath::ofCollection()`. `POST /accounts` — сам корень; `POST /accounts/101/api-keys` — аккаунт 101 предок.
 *    Узел с `id` НИЖЕ `data` — другое: цель связи известна из адреса, клиент эту связь не присылает
 *    (`POST /employees/7/accounts`: ссылка аккаунта на сотрудника 7).
 * Предки в документе не участвуют; разбор возвращает их отдельно (`getAddress()`) — для проверки существования и
 * привязки ребёнка, которые сегодня делает `EntityRouteParentWriter`.
 *
 * Что это даёт:
 *  - поддерево — самостоятельная схема, её можно собрать отдельно и вставить в другую: `getEmployeeSchema()` стоит в
 *    схеме аккаунта как есть;
 *  - идентификатор из адреса — поле того же класса, отдельный класс для него не нужен.
 *
 * Откуда что берётся:
 *  - вид связи, колонки и `required` — из `getRelationships()` ресурса, ОТ которого идёт путь; имени у ресурса нет —
 *    ошибка схемы (`LogicException`);
 *  - путь, которого в схеме нет, на этом адресе не существует, хотя ресурс его и объявляет (запросы 1 и 3: связь
 *    `driver → employee`);
 *  - ФОРМУ связи задаёт документ: `{type, id}` — ссылка на существующий ресурс, `{type, lid}` — новый ресурс из
 *    `included`. Можно ли ресурс создавать, говорит интерфейс `InsertInterface` (запрос 7: `legal-person` — 403). Поэтому
 *    ссылка по внешнему ключу `account.employee` принимает и нового сотрудника (запрос 1), и существующего
 *    (запрос 6) — пункт 29;
 *  - в изменяемом ресурсе (`PATCH`) форм больше, правила те же, что в парсере `src`: `{type, id}` и ресурс в
 *    `included` — изменение цели (запрос 8; у ссылки — только класса `OneToOne`, пункт 26); `{type, id}` без ресурса —
 *    у ссылки новое значение ссылки, у связи по владению «оставить как есть»; `{type, lid}` — новый ресурс (у связи
 *    по владению вместо прежнего); `null` — у ссылки очистить, у связи по владению удалить ребёнка.
 *
 * Проверка правил приложения — отдельный механизм (`validate()`), схема о ней не знает; запросы `PATCH` здесь идут
 * без неё. Не сделано: классы значений атрибутов, список ссылок на существующие ресурсы (пункт 28), связь «ко многим»
 * в `PATCH`, `DELETE`, проверка существования ресурсов из адреса, чтение (`include`), запись; адрес не может запретить
 * одну из форм связи; в `PATCH` нельзя назначить цель ссылки из адреса (узел с `id` там всегда шаг адреса).
 *
 * Вид дерева (один класс, ресурс в каждом узле) и правило «адрес в схеме работает как `RoutePath`» — решения
 * пользователя. Мои решения, не подтверждены: форма связи —
 * из документа; `required` — из ресурса; имена.
 */

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\SchemaTree;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Closure;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\MetadataInterface;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\LocalIdentity;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use LogicException;
use Psr\Container\ContainerInterface;

require __DIR__ . '/../vendor/autoload.php';

// =====================================================================================================================
// Описание: семь таблиц, семь ресурсов. Связи объявлены в ресурсах, как обычно; какие из них действуют на
// адресе, говорит схема
// =====================================================================================================================

final class LegalPersonEntity extends DatabaseEntitySource
{
    public const array TABLE = ['legal_person'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

final class EmployeeEntity extends DatabaseEntitySource
{
    public const array TABLE = ['employee'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string FIRST_NAME = 'first_name';

    #[EntityAttribute(type: self::STRING)]
    public const string LAST_NAME = 'last_name';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: LegalPersonEntity::class)]
    public const string LEGAL_PERSON_ID = 'legal_person_id';
}

final class DriverEntity extends DatabaseEntitySource
{
    public const array TABLE = ['employee_driver'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string EMPLOYEE_ID = 'employee_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LICENSE_NUMBER = 'license_number';
}

final class AccountEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string TIME_ZONE = 'time_zone';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: EmployeeEntity::class, nullable: true)]
    public const string EMPLOYEE_ID = 'employee_id';
}

final class CredentialEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account_auth_credential'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';

    #[EntityAttribute(type: self::STRING)]
    public const string PASSWORD = 'password';
}

final class TemporaryAccountEntity extends DatabaseEntitySource
{
    public const array TABLE = ['temporary_account'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

final class ApiKeyEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account_api_key'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: AccountEntity::class)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

/**
 * Ключ доступа аккаунта. Связи с аккаунтом не объявляет: ключ привязывается к аккаунту адресом.
 */
#[ResourceAttribute('id', column: ApiKeyEntity::ID)]
#[ResourceAttribute('name', column: ApiKeyEntity::NAME, required: self::INSERT)]
final class ApiKeyResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'api-key';
    }

    public static function getModel(): string
    {
        return ApiKeyEntity::class;
    }
}

#[ResourceAttribute('id', column: LegalPersonEntity::ID)]
#[ResourceAttribute('name', column: LegalPersonEntity::NAME)]
final class LegalPersonResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'legal-person';
    }

    public static function getModel(): string
    {
        return LegalPersonEntity::class;
    }
}

#[ResourceAttribute('id', column: EmployeeEntity::ID)]
#[ResourceAttribute('first_name', column: EmployeeEntity::FIRST_NAME, required: self::INSERT)]
#[ResourceAttribute('last_name', column: EmployeeEntity::LAST_NAME, required: self::INSERT)]
final class EmployeeResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'employee';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'legal-person' => new ManyToOne(
                resource: LegalPersonResource::class,
                relation: [EmployeeEntity::LEGAL_PERSON_ID, LegalPersonEntity::ID],
                required: self::INSERT,
            ),
            'driver' => new OneToOne(
                resource: DriverResource::class,
                relation: [EmployeeEntity::ID, DriverEntity::EMPLOYEE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return EmployeeEntity::class;
    }
}

/**
 * Водитель. Связь `employee` объявлена в ресурсе и обязательна при создании — для адреса, где водитель корень
 * (`POST /employees/drivers`, без схемы). Под схемой другого адреса это объявление не читается.
 */
#[ResourceAttribute('id', column: DriverEntity::EMPLOYEE_ID)]
#[ResourceAttribute('license_number', column: DriverEntity::LICENSE_NUMBER, required: self::INSERT)]
final class DriverResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'driver';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'employee' => new OneToOne(
                resource: EmployeeResource::class,
                relation: [DriverEntity::EMPLOYEE_ID, EmployeeEntity::ID],
                required: self::INSERT,
            ),
        ];
    }

    public static function getModel(): string
    {
        return DriverEntity::class;
    }
}

#[ResourceAttribute('id', column: AccountEntity::ID)]
#[ResourceAttribute('time_zone', column: AccountEntity::TIME_ZONE, required: self::INSERT)]
final class AccountResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'account';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'credential' => new OneToOne(
                resource: CredentialResource::class,
                relation: [AccountEntity::ID, CredentialEntity::ACCOUNT_ID],
            ),
            'temporary-account' => new OneToOne(
                resource: TemporaryAccountResource::class,
                relation: [AccountEntity::ID, TemporaryAccountEntity::ACCOUNT_ID],
            ),
            // Ссылка по внешнему ключу: ключ сотрудника лежит в строке аккаунта
            'employee' => new OneToOne(
                resource: EmployeeResource::class,
                relation: [AccountEntity::EMPLOYEE_ID, EmployeeEntity::ID],
            ),
            'api-keys' => new OneToMany(
                resource: ApiKeyResource::class,
                relation: [AccountEntity::ID, ApiKeyEntity::ACCOUNT_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return AccountEntity::class;
    }
}

#[ResourceAttribute('id', column: CredentialEntity::ACCOUNT_ID)]
#[ResourceAttribute('login', column: CredentialEntity::LOGIN, required: self::INSERT)]
#[ResourceAttribute('password', column: CredentialEntity::PASSWORD, mode: self::WRITE, required: self::INSERT)]
final class CredentialResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'credential';
    }

    public static function getModel(): string
    {
        return CredentialEntity::class;
    }
}

#[ResourceAttribute('id', column: TemporaryAccountEntity::ACCOUNT_ID)]
#[ResourceAttribute('name', column: TemporaryAccountEntity::NAME, required: self::INSERT)]
final class TemporaryAccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'temporary-account';
    }

    public static function getModel(): string
    {
        return TemporaryAccountEntity::class;
    }
}

// =====================================================================================================================
// Новое в библиотеке: схема адреса и разбор документа по ней
// =====================================================================================================================

/**
 * Схема адреса — дерево из одного класса: ресурс узла и разрешённые пути от него. Схему строит контроллер. Корень —
 * ресурс адреса; узел ниже — цель связи, названной ключом у родителя. Описание связи (вид, колонки, `required`)
 * берётся из `getRelationships()` ресурса родителя; связи, не названной в схеме, на адресе нет.
 */
final readonly class Schema
{
    /**
     * @param class-string<AbstractResource> $resource      ресурс узла; ниже корня обязан совпасть с целью связи
     * @param array<string, Schema>          $relationships имя связи ресурса узла → схема её цели
     * @param int|null                       $id            идентификатор ресурса узла, известный контроллеру из
     *                                                      адреса: шаг адреса (предок либо сам изменяемый ресурс)
     *                                                      или, ниже `data` в `POST`, цель связи — см. `getAddress()`
     */
    public function __construct(
        public string $resource,
        public array $relationships = [],
        public ?int $id = null,
    ) {}
}

/**
 * Идентификатор из адреса: строка → целое. Неканоническая запись (`abc`, `0101`, число длиннее 64 бит) — ресурса с
 * таким адресом нет, 404. То, что сегодня делает `Route\RouteSegment::ofAddress()`.
 *
 * @param class-string<AbstractResource> $resource
 */
function getAddressId(string $resource, string $id): int
{
    if (!isCanonicalId(id: $id)) {
        throw new ResourceNotFoundException(
            type: $resource::getType(),
            parameter: 'id',
            value: $id,
        );
    }

    return (int) $id;
}

/**
 * id в канонической записи: строка цифр без ведущих нулей, не больше `PHP_INT_MAX`.
 */
function isCanonicalId(string $id): bool
{
    return ctype_digit($id) && (string) (int) $id === $id;
}

/**
 * Адрес в схеме — так же, как его описывал `RoutePath`: от корня вниз идут узлы с `id` — предки, у каждого ровно одна
 * связь (следующий шаг адреса), и это связь по владению от родителя к ребёнку. Узел `data`:
 *  - `UPDATE` — последний узел с `id` (у всех узлов адреса есть `id`);
 *  - `INSERT` — первый узел без `id` (корень без `id` — предков нет).
 *
 * @param int $method `AbstractResource::INSERT` либо `UPDATE`
 * @return array{
 *     data: Schema,
 *     ancestors: list<array{resource: class-string<AbstractResource>, id: int, relationship: string}>,
 * } `ancestors` — от дальнего к ближнему; `relationship` — связь предка, ведущая к следующему узлу адреса
 */
function getAddress(Schema $schema, int $method): array
{
    $is_update = $method === AbstractResource::UPDATE;
    if ($is_update && $schema->id === null) {
        throw new LogicException("Schema of an update needs the id of {$schema->resource}");
    }
    $ancestors = [];
    $node = $schema;
    while ($node->id !== null) {
        $steps = $is_update
            ? array_filter($node->relationships, static fn(Schema $child): bool => $child->id !== null)
            : $node->relationships;
        if ($is_update && $steps === []) {
            break;
        }
        // У предка ровно одна связь — та, что ведёт дальше по адресу
        if (count($node->relationships) !== 1 || count($steps) !== 1) {
            throw new LogicException("Ancestor {$node->resource} of the address takes exactly one relationship");
        }
        $name = array_key_first($steps);
        $relationship = $node->resource::getRelationship($name)
            ?? throw new LogicException("Schema names relationship {$name}, {$node->resource} does not declare it");
        if ($relationship->resource !== $steps[$name]->resource) {
            throw new LogicException("Schema of {$node->resource}::{$name} must describe {$relationship->resource}");
        }
        if ($relationship->relation[0] !== $node->resource::getPrimaryKeyColumnName()) {
            throw new LogicException("{$node->resource}::{$name} is not an owner-side relationship: it cannot be a step of the address");
        }
        $ancestors[] = ['resource' => $node->resource, 'id' => $node->id, 'relationship' => $name];
        $node = $steps[$name];
    }

    return ['data' => $node, 'ancestors' => $ancestors];
}

/**
 * Общая часть разбора документа записи по схеме адреса: указатель `included`, содержимое ресурса по узлу схемы,
 * формы связей. Наследники — по одному на операцию (`SchemaInsertDocumentParser`, `SchemaUpdateDocumentParser`):
 * операция и говорит, какой узел схемы соответствует `data` (`getAddress()`). В базу не ходит.
 *
 * Ссылки на существующие ресурсы — в `references`; операции связанных ресурсов (создание, изменение, «оставить»,
 * удаление) — в `relationships`. Ошибка клиента — `InvalidDocumentException` с указателем.
 *
 * Пути — только из схемы, описание названной связи — из ресурса, форма связи — из документа. Объект одноразовый:
 * держит указатель использованных ресурсов `included`.
 */
abstract class SchemaDocumentParser
{
    /** @var array<string, array{item: array<string, mixed>, pointer: string}> `type:lid:…` / `type:id:…` → ресурс */
    private array $included = [];

    /** @var array<string, true> */
    private array $used = [];

    /**
     * Форма документа и указатель `included`.
     *
     * @return array<string, mixed> ресурс `data`
     */
    protected function getData(mixed $document): array
    {
        if (!is_array($document) || !is_array($document['data'] ?? null)) {
            throw new InvalidDocumentException(
                detail: 'data must be a resource object',
                pointer: '/data',
            );
        }
        foreach ($document['included'] ?? [] as $index => $item) {
            $lid = is_array($item) ? $item['lid'] ?? null : null;
            $id = is_array($item) ? $item['id'] ?? null : null;
            $is_identified = is_string($lid) !== (is_string($id) && isCanonicalId(id: $id));
            if (!is_array($item) || !is_string($item['type'] ?? null) || !$is_identified) {
                throw new InvalidDocumentException(
                    detail: 'an included resource needs type and either lid or id',
                    pointer: "/included/{$index}",
                );
            }
            $key = is_string($lid) ? "{$item['type']}:lid:{$lid}" : "{$item['type']}:id:{$id}";
            $this->included[$key] = ['item' => $item, 'pointer' => "/included/{$index}"];
        }

        return $document['data'];
    }

    /**
     * Каждый ресурс `included` должен быть использован документом.
     */
    protected function throwIfUnused(): void
    {
        foreach ($this->included as $key => $entry) {
            if (!isset($this->used[$key])) {
                throw new InvalidDocumentException(
                    detail: "{$key} is not used by the document",
                    pointer: $entry['pointer'],
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $item ресурс документа: `data` либо элемент `included`
     */
    protected function getInsertOperation(array $item, Schema $schema, string $pointer): InsertOperation
    {
        $content = $this->getContent(item: $item, schema: $schema, method: AbstractResource::INSERT, pointer: $pointer);

        return new InsertOperation(
            resource: $schema->resource,
            identity: isset($item['lid']) ? new LocalIdentity(lid: $item['lid']) : null,
            attributes: new AttributeValues(
                values: $content['attributes'],
            ),
            references: new ReferenceValues(
                values: $content['references'],
            ),
            relationships: $content['relationships'],
        );
    }

    /**
     * @param array<string, mixed> $item ресурс документа: `data` либо элемент `included`
     */
    protected function getUpdateOperation(array $item, Schema $schema, int $id, string $pointer): UpdateOperation
    {
        $content = $this->getContent(item: $item, schema: $schema, method: AbstractResource::UPDATE, pointer: $pointer);

        return new UpdateOperation(
            resource: $schema->resource,
            identity: new PersistentIdentity(
                id: $id,
            ),
            attributes: new AttributeValues(
                values: $content['attributes'],
            ),
            references: new ReferenceValues(
                values: $content['references'],
            ),
            relationships: $content['relationships'],
        );
    }

    /**
     * Содержимое ресурса документа по узлу схемы: атрибуты, ссылки и операции связанных ресурсов.
     *
     * @param array<string, mixed> $item   ресурс документа: `data` либо элемент `included`
     * @param Schema               $schema узел схемы этого ресурса
     * @param int                  $method операция над ресурсом: `AbstractResource::INSERT` либо `UPDATE`
     * @return array{
     *     attributes: array<string, mixed>,
     *     references: array<string, PersistentIdentity|null>,
     *     relationships: array<string, RelationshipOperation>,
     * }
     */
    private function getContent(array $item, Schema $schema, int $method, string $pointer): array
    {
        $resource = $schema->resource;
        $is_new = $method === AbstractResource::INSERT;
        if (($item['type'] ?? null) !== $resource::getType()) {
            throw new InvalidDocumentException(
                detail: "type must be {$resource::getType()}",
                pointer: "{$pointer}/type",
            );
        }
        if (!$resource::isMethodAllowed($method)) {
            throw new InvalidDocumentException(
                detail: "{$resource::getType()} cannot be " . ($is_new ? 'created' : 'changed'),
                pointer: $pointer,
                status: '403',
            );
        }
        $sent = $item['relationships'] ?? [];
        if (!is_array($sent)) {
            throw new InvalidDocumentException(
                detail: 'relationships must be an object',
                pointer: "{$pointer}/relationships",
            );
        }
        // Путь, которого нет в схеме, на этом адресе не существует — что бы ни объявлял ресурс
        foreach (array_keys($sent) as $name) {
            if (!isset($schema->relationships[$name])) {
                throw new InvalidDocumentException(
                    detail: "relationship {$name} of {$resource::getType()} is not in the schema of this address",
                    pointer: "{$pointer}/relationships/{$name}",
                );
            }
        }

        $references = [];
        $relationships = [];
        foreach ($schema->relationships as $name => $node) {
            // Описание названной связи — из ресурса, от которого идёт путь; узел схемы обязан называть её цель
            $relationship = $resource::getRelationship($name)
                ?? throw new LogicException("Schema names relationship {$name}, {$resource} does not declare it");
            if ($node->resource !== $relationship->resource) {
                throw new LogicException("Schema of {$resource}::{$name} must describe {$relationship->resource}, {$node->resource} given");
            }
            $relationship_pointer = "{$pointer}/relationships/{$name}";
            if ($node->id !== null) {
                if (array_key_exists($name, $sent)) {
                    throw new InvalidDocumentException(
                        detail: "relationship {$name} is set by the address",
                        pointer: $relationship_pointer,
                    );
                }
                $references[$name] = new PersistentIdentity(
                    id: $node->id,
                );
                continue;
            }
            $data = is_array($sent[$name] ?? null) ? $sent[$name]['data'] ?? null : null;
            if (($relationship->required & $method) !== 0 && ($data === null || $data === [])) {
                throw new InvalidDocumentException(
                    detail: "relationship {$name} of {$resource::getType()} is required",
                    pointer: "{$pointer}/relationships",
                );
            }
            if (!array_key_exists($name, $sent)) {
                continue;
            }
            if ($relationship instanceof OneToMany) {
                $relationships[$name] = $this->getNewChildren(name: $name, node: $node, data: $data, is_new: $is_new, pointer: $relationship_pointer);
                continue;
            }
            $value = $this->getToOne(
                name: $name,
                node: $node,
                data: $data,
                is_new: $is_new,
                // Ссылка по внешнему ключу: ключ цели лежит в строке этого ресурса
                is_foreign: $resource::getForeignRelationship($name) !== null,
                is_shared: $relationship instanceof ManyToOne,
                pointer: $relationship_pointer,
            );
            if ($value instanceof RelationshipOperation) {
                $relationships[$name] = $value;
            } else {
                $references[$name] = $value;
            }
        }

        return [
            'attributes' => self::getAttributes(resource: $resource, item: $item, method: $method, pointer: $pointer),
            'references' => $references,
            'relationships' => $relationships,
        ];
    }

    /**
     * Связь «к одному» по форме, которую прислал клиент. Ссылка на существующий ресурс возвращается идентификатором
     * (или `null`) — в `references`; операция над связанным ресурсом — `RelationshipOperation`.
     *
     * @param bool $is_new     ресурс-владелец создаётся этим документом
     * @param bool $is_foreign связь — ссылка по внешнему ключу; иначе связь по владению
     * @param bool $is_shared  на цель ссылаются многие (`ManyToOne`) — изменять её через одного из них нельзя
     */
    private function getToOne(
        string $name,
        Schema $node,
        mixed $data,
        bool $is_new,
        bool $is_foreign,
        bool $is_shared,
        string $pointer,
    ): PersistentIdentity|RelationshipOperation|null {
        $target = $node->resource;
        if ($data === null) {
            if ($is_foreign) {
                return null;
            }
            if ($is_new) {
                throw new InvalidDocumentException(
                    detail: 'a new resource has no child to remove',
                    pointer: "{$pointer}/data",
                );
            }
            if (!$target::isMethodAllowed(AbstractResource::DELETE)) {
                throw new InvalidDocumentException(
                    detail: "{$target::getType()} cannot be deleted",
                    pointer: "{$pointer}/data",
                    status: '403',
                );
            }

            // Удалить ребёнка: замена связи пустым составом
            return new RelationshipOperation(
                replace: true,
                children: [],
            );
        }
        if (is_array($data) && isset($data['lid'])) {
            return new RelationshipOperation(
                // У существующего владельца новый ребёнок по владению встаёт вместо прежнего
                replace: !$is_new && !$is_foreign,
                children: [$this->getNewChild(name: $name, schema: $node, data: $data, pointer: $pointer)],
            );
        }
        $id = is_array($data) ? $data['id'] ?? null : null;
        if (!is_array($data) || ($data['type'] ?? null) !== $target::getType() || !is_string($id) || !isCanonicalId(id: $id)) {
            throw new InvalidDocumentException(
                detail: "{$name} takes {type, id}, {type, lid} or null of type {$target::getType()}",
                pointer: "{$pointer}/data",
            );
        }
        $identity = new PersistentIdentity(
            id: (int) $id,
        );
        if (!$is_foreign && $is_new) {
            throw new InvalidDocumentException(
                detail: 'a new resource has no existing children: use lid',
                pointer: "{$pointer}/data",
            );
        }
        $key = "{$target::getType()}:id:{$id}";
        // Ресурс цели в included — документ изменяет цель; ссылка `ManyToOne` и новый владелец остаются ссылкой
        if (isset($this->included[$key]) && !$is_new && !$is_shared) {
            $this->markUsed(key: $key, pointer: $pointer);

            return new RelationshipOperation(
                replace: false,
                children: [
                    $this->getUpdateOperation(item: $this->included[$key]['item'], schema: $node, id: $identity->id, pointer: $this->included[$key]['pointer']),
                ],
            );
        }
        if ($is_foreign) {
            return $identity;
        }

        // Ребёнок по владению назван без данных — оставить как есть
        return new RelationshipOperation(
            replace: false,
            children: [
                new KeepOperation(
                    resource: $target,
                    identity: $identity,
                ),
            ],
        );
    }

    /**
     * Связь «ко многим»: список новых ресурсов у нового владельца. В `PATCH` список — полный состав связи; этого в
     * прототипе нет.
     */
    private function getNewChildren(string $name, Schema $node, mixed $data, bool $is_new, string $pointer): RelationshipOperation
    {
        if (!$is_new) {
            throw new LogicException("To-many relationship {$name} in PATCH is not in the prototype");
        }
        if (!is_array($data) || !array_is_list($data)) {
            throw new InvalidDocumentException(
                detail: "{$name} must be a list of new resources",
                pointer: "{$pointer}/data",
            );
        }

        return new RelationshipOperation(
            replace: false,
            children: array_map(
                fn(mixed $element): InsertOperation => $this->getNewChild(name: $name, schema: $node, data: $element, pointer: $pointer),
                $data,
            ),
        );
    }

    /**
     * Атрибуты ресурса документа — по описанию ресурса: имя известно, атрибут записываемый, обязательные для этой
     * операции присланы (у нового ресурса — и не `null`).
     *
     * @param class-string<AbstractResource> $resource
     * @param array<string, mixed>           $item
     * @return array<string, mixed>
     */
    private static function getAttributes(string $resource, array $item, int $method, string $pointer): array
    {
        $values = $item['attributes'] ?? [];
        if (!is_array($values)) {
            throw new InvalidDocumentException(
                detail: 'attributes must be an object',
                pointer: "{$pointer}/attributes",
            );
        }
        foreach (array_keys($values) as $name) {
            $attribute = $resource::getAttribute((string) $name);
            $is_written = $attribute !== null
                && ($attribute->mode & MetadataInterface::WRITE) !== 0
                && $attribute->constraint !== MetadataInterface::PRIMARY;
            if (!$is_written) {
                throw new InvalidDocumentException(
                    detail: "attribute {$name} of {$resource::getType()} cannot be written",
                    pointer: "{$pointer}/attributes/{$name}",
                );
            }
        }
        foreach ($resource::getAttributeMap() as $name => $attribute) {
            $is_sent = $method === AbstractResource::INSERT ? isset($values[$name]) : array_key_exists($name, $values);
            if (($attribute->required & $method) !== 0 && !$is_sent) {
                throw new InvalidDocumentException(
                    detail: "attribute {$name} of {$resource::getType()} is required",
                    pointer: "{$pointer}/attributes",
                );
            }
        }

        return $values;
    }

    /**
     * Новый связанный ресурс: `{type, lid}` → ресурс из `included` → его операция по узлу схемы цели.
     */
    private function getNewChild(string $name, Schema $schema, mixed $data, string $pointer): InsertOperation
    {
        $type = $schema->resource::getType();
        $lid = is_array($data) ? $data['lid'] ?? null : null;
        if (!is_array($data) || ($data['type'] ?? null) !== $type || !is_string($lid) || isset($data['id'])) {
            throw new InvalidDocumentException(
                detail: "{$name} takes a new {$type}: {type, lid}",
                pointer: "{$pointer}/data",
            );
        }
        $key = "{$type}:lid:{$lid}";
        if (!isset($this->included[$key])) {
            throw new InvalidDocumentException(
                detail: "{$key} is not in included",
                pointer: "{$pointer}/data",
            );
        }
        $this->markUsed(key: $key, pointer: $pointer);

        return $this->getInsertOperation(item: $this->included[$key]['item'], schema: $schema, pointer: $this->included[$key]['pointer']);
    }

    /**
     * Каждый ресурс `included` используется документом ровно один раз.
     */
    private function markUsed(string $key, string $pointer): void
    {
        if (isset($this->used[$key])) {
            throw new InvalidDocumentException(
                detail: "{$key} is used more than once",
                pointer: "{$pointer}/data",
            );
        }
        $this->used[$key] = true;
    }
}

/**
 * Разбор документа `POST` по схеме адреса.
 *
 * Поток: документ + схема → `InsertOperation` ресурса `data` — первого узла схемы без `id`; узлы с `id` над ним —
 * предки, в документе их нет.
 */
final class SchemaInsertDocumentParser extends SchemaDocumentParser
{
    public function parse(mixed $document, Schema $schema): InsertOperation
    {
        $node = getAddress(schema: $schema, method: AbstractResource::INSERT)['data'];
        $operation = $this->getInsertOperation(item: $this->getData(document: $document), schema: $node, pointer: '/data');
        $this->throwIfUnused();

        return $operation;
    }
}

/**
 * Разбор документа `PATCH` по схеме адреса.
 *
 * Поток: документ + схема → `UpdateOperation` ресурса `data` — последнего узла схемы с `id`; идентификатор берётся из
 * узла, `data.id` обязан с ним совпасть (иначе 409). Узлы с `id` над ним — предки, в документе их нет.
 */
final class SchemaUpdateDocumentParser extends SchemaDocumentParser
{
    public function parse(mixed $document, Schema $schema): UpdateOperation
    {
        $node = getAddress(schema: $schema, method: AbstractResource::UPDATE)['data'];
        $data = $this->getData(document: $document);
        // Идентификатор — из адреса; документ обязан назвать тот же ресурс
        if (($data['id'] ?? null) !== (string) $node->id) {
            throw new InvalidDocumentException(
                detail: "id must be {$node->id}, as in the address",
                pointer: '/data/id',
                status: '409',
            );
        }
        $operation = $this->getUpdateOperation(item: $data, schema: $node, id: $node->id, pointer: '/data');
        $this->throwIfUnused();

        return $operation;
    }
}

/**
 * Проверка документа правилом приложения — отдельно от схемы: проверяющий получает корневую операцию со всем
 * поддеревом и отказывает исключением. Имя класса → объект из контейнера (он обязан быть вызываемым), замыкание —
 * как есть. Как операция получена — разбором по схеме или парсером `src`, — проверке не важно.
 *
 * @param class-string|\Closure(WriteOperation): void $validation
 */
function validate(string|Closure $validation, WriteOperation $operation, ContainerInterface $container): void
{
    $validator = $validation instanceof Closure ? $validation : $container->get($validation);
    if (!is_callable($validator)) {
        throw new LogicException("{$validation} has no __invoke() method");
    }
    $validator($operation);
}

// =====================================================================================================================
// Приложение: правило и сценарий адреса POST /accounts
// =====================================================================================================================

/**
 * Вид аккаунта следует из состава документа: `credential` — аккаунт с логином, `temporary-account` — временный.
 * У временного аккаунта нет ни логина, ни сотрудника; аккаунту с логином сотрудник обязателен.
 */
final readonly class AccountInsertValidation
{
    public function __invoke(WriteOperation $operation): void
    {
        if (!$operation instanceof InsertOperation) {
            return;
        }
        $is_temporary = $operation->getRelationship(name: 'temporary-account') !== null;
        $has_credential = $operation->getRelationship(name: 'credential') !== null;
        $has_employee = $operation->references->has('employee') || $operation->getRelationship(name: 'employee') !== null;
        if ($is_temporary === $has_credential) {
            throw new InvalidDocumentException(
                detail: 'an account takes either a credential or a temporary-account',
                pointer: null,
            );
        }
        if ($is_temporary && $has_employee) {
            throw new InvalidDocumentException(
                detail: 'a temporary account cannot have an employee',
                pointer: null,
            );
        }
        if ($has_credential && !$has_employee) {
            throw new InvalidDocumentException(
                detail: 'an account with a credential needs an employee',
                pointer: null,
            );
        }
    }
}

/**
 * Дерево операций строками — то, что получает сценарий приложения (здесь он только печатает).
 */
function getOperationTree(WriteOperation $operation, string $indent = ''): string
{
    $type = $operation->resource::getType();
    if ($operation instanceof KeepOperation) {
        return "{$indent}keep {$type} {$operation->identity->id}\n";
    }
    if (!$operation instanceof InsertOperation && !$operation instanceof UpdateOperation) {
        throw new LogicException('Unknown operation ' . $operation::class);
    }
    $references = array_map(
        static fn(?PersistentIdentity $identity): ?int => $identity?->id,
        $operation->references->toArray(),
    );
    $title = $operation instanceof UpdateOperation
        ? "update {$type} {$operation->identity->id}"
        : "insert {$type}" . ($operation->identity === null ? '' : " ({$operation->identity->lid})");
    $tree = "{$indent}{$title} " . json_encode($operation->attributes->toArray())
        . ($references === [] ? '' : ' references ' . json_encode($references)) . "\n";
    foreach ($operation->relationships as $name => $relationship) {
        $tree .= "{$indent}  {$name}" . ($relationship->replace ? ' (replace)' : '') . ":\n";
        foreach ($relationship->children as $child) {
            $tree .= getOperationTree(operation: $child, indent: "{$indent}    ");
        }
    }

    return $tree;
}

/**
 * Схема нового сотрудника: клиент (ссылка) и водитель. Самостоятельное поддерево — годится любому адресу, где
 * создаётся сотрудник. Путь `driver → employee` не назван: сотрудник водителя известен из самого документа.
 */
function getEmployeeSchema(): Schema
{
    return new Schema(
        resource: EmployeeResource::class,
        relationships: [
            'legal-person' => new Schema(
                resource: LegalPersonResource::class,
            ),
            'driver' => new Schema(
                resource: DriverResource::class,
            ),
        ],
    );
}

/**
 * Схема адреса `POST /accounts`: аккаунт с логином либо временный и его сотрудник — новый или существующий.
 */
function getAccountSchema(): Schema
{
    return new Schema(
        resource: AccountResource::class,
        relationships: [
            'credential' => new Schema(
                resource: CredentialResource::class,
            ),
            'temporary-account' => new Schema(
                resource: TemporaryAccountResource::class,
            ),
            // Готовое поддерево
            'employee' => getEmployeeSchema(),
        ],
    );
}

/**
 * Схема адреса `POST /employees/{id}/accounts`: аккаунт с логином для существующего сотрудника. Идентификатор
 * сотрудника из адреса стоит в узле `employee` — вместо `RoutePath`; клиент эту связь не присылает. Временного
 * аккаунта на этом адресе нет вовсе: у него не бывает сотрудника.
 */
function getEmployeeAccountSchema(int $employee_id): Schema
{
    return new Schema(
        resource: AccountResource::class,
        relationships: [
            'credential' => new Schema(
                resource: CredentialResource::class,
            ),
            'employee' => new Schema(
                resource: EmployeeResource::class,
                id: $employee_id,
            ),
        ],
    );
}

/**
 * Схема адреса `PATCH /accounts/{id}`: идентификатор аккаунта из адреса стоит у КОРНЯ — документ изменяет этот
 * аккаунт. Пути — логин и сотрудник (то же поддерево, что при создании). Временного аккаунта на этом адресе нет.
 */
function getAccountUpdateSchema(int $account_id): Schema
{
    return new Schema(
        resource: AccountResource::class,
        relationships: [
            'credential' => new Schema(
                resource: CredentialResource::class,
            ),
            'employee' => getEmployeeSchema(),
        ],
        id: $account_id,
    );
}

/**
 * Схема адреса `PATCH /accounts/{id}/api-keys/{id}`: адрес — цепочка узлов с `id`, как сегменты `RoutePath`. Аккаунт —
 * предок, ключ — последний узел с `id`: его и изменяет документ.
 */
function getApiKeyUpdateSchema(int $account_id, int $api_key_id): Schema
{
    return new Schema(
        resource: AccountResource::class,
        relationships: [
            'api-keys' => new Schema(
                resource: ApiKeyResource::class,
                id: $api_key_id,
            ),
        ],
        id: $account_id,
    );
}

/**
 * Схема адреса `POST /accounts/{id}/api-keys`: аккаунт — предок, ключ — первый узел без `id`: его создаёт документ.
 */
function getApiKeyInsertSchema(int $account_id): Schema
{
    return new Schema(
        resource: AccountResource::class,
        relationships: [
            'api-keys' => new Schema(
                resource: ApiKeyResource::class,
            ),
        ],
        id: $account_id,
    );
}

/**
 * Предки адреса строкой — то, что вместе с деревом операций получает запись (проверка существования, привязка).
 *
 * @param list<array{resource: class-string<AbstractResource>, id: int, relationship: string}> $ancestors
 */
function getAncestorLine(array $ancestors): string
{
    return implode(' → ', array_map(
        static fn(array $ancestor): string => "{$ancestor['resource']::getType()} {$ancestor['id']} ({$ancestor['relationship']})",
        $ancestors,
    ));
}

$container = new ArrayContainer(
    services: [
        new AccountInsertValidation(),
    ],
);

// =====================================================================================================================
// Запрос 1. Документ пункта 30: аккаунт с логином, новый сотрудник (ссылка по внешнему ключу, lid) и его водитель.
// Контроллер: схема адреса → разбор по схеме → проверка правила (отдельный вызов) → сценарий. Водитель принят без связи employee, хотя
// DriverResource объявляет её обязательной: путь driver → employee в схеме не назван. Форму связей задаёт документ
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => [
            'credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']],
            'employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']],
        ],
    ],
    'included' => [
        ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'ivan@example.test', 'password' => 'secret']],
        [
            'type' => 'employee',
            'lid' => 'e1',
            'attributes' => ['first_name' => 'Ivan', 'last_name' => 'Petrov'],
            'relationships' => [
                'legal-person' => ['data' => ['type' => 'legal-person', 'id' => '11']],
                'driver' => ['data' => ['type' => 'driver', 'lid' => 'd1']],
            ],
        ],
        ['type' => 'driver', 'lid' => 'd1', 'attributes' => ['license_number' => 'AB123456']],
    ],
];

echo "== 1. POST /accounts: account with a credential, a new employee and a driver\n", json_encode($document), "\n";
$schema = getAccountSchema();
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 2. Временный аккаунт с новым сотрудником: по схеме документ верен (обе связи на адресе есть), отказывает
// правило приложения — до сценария
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => [
            'temporary-account' => ['data' => ['type' => 'temporary-account', 'lid' => 't1']],
            'employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']],
        ],
    ],
    'included' => [
        ['type' => 'temporary-account', 'lid' => 't1', 'attributes' => ['name' => 'Carrier Ivanov']],
        [
            'type' => 'employee',
            'lid' => 'e1',
            'attributes' => ['first_name' => 'Ivan', 'last_name' => 'Petrov'],
            'relationships' => ['legal-person' => ['data' => ['type' => 'legal-person', 'id' => '11']]],
        ],
    ],
];

echo "== 2. POST /accounts: temporary account with a new employee\n", json_encode($document), "\n";
$schema = getAccountSchema();
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 3. Правило схемы: водитель называет связь employee, которую объявляет его ресурс. На этом адресе её в схеме
// нет — 400 с указателем
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => [
            'credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']],
            'employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']],
        ],
    ],
    'included' => [
        ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'ivan@example.test', 'password' => 'secret']],
        [
            'type' => 'employee',
            'lid' => 'e1',
            'attributes' => ['first_name' => 'Ivan', 'last_name' => 'Petrov'],
            'relationships' => [
                'legal-person' => ['data' => ['type' => 'legal-person', 'id' => '11']],
                'driver' => ['data' => ['type' => 'driver', 'lid' => 'd1']],
            ],
        ],
        [
            'type' => 'driver',
            'lid' => 'd1',
            'attributes' => ['license_number' => 'AB123456'],
            'relationships' => ['employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']]],
        ],
    ],
];

echo "== 3. POST /accounts: the driver names its employee\n";
$schema = getAccountSchema();
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 4. Идентификатор в схеме вместо RoutePath: POST /employees/7/accounts — аккаунт с логином для существующего
// сотрудника 7. Контроллер ставит id в связь employee схемы; клиент связь не присылает, в операции она — ссылка
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => ['credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']]],
    ],
    'included' => [
        ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'anna@example.test', 'password' => 'secret']],
    ],
];

echo "== 4. POST /employees/7/accounts: account for the existing employee 7\n", json_encode($document), "\n";
$schema = getEmployeeAccountSchema(employee_id: 7);
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 5. Тот же адрес, но клиент прислал связь employee сам — её назначает адрес, 400
// =====================================================================================================================

$document['data']['relationships']['employee'] = ['data' => ['type' => 'employee', 'id' => '8']];

echo "== 5. POST /employees/7/accounts: the client names another employee\n";
$schema = getEmployeeAccountSchema(employee_id: 7);
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n";
}

// =====================================================================================================================
// Запрос 6. Форму задаёт документ: та же схема POST /accounts, но сотрудник назван по id — существующий. В операции
// он ссылка, а не новый ресурс
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => [
            'credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']],
            'employee' => ['data' => ['type' => 'employee', 'id' => '7']],
        ],
    ],
    'included' => [
        ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'anna@example.test', 'password' => 'secret']],
    ],
];

echo "\n== 6. POST /accounts: account for the existing employee 7 named by id\n", json_encode($document), "\n";
$schema = getAccountSchema();
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 7. Новый ресурс там, где его создавать нельзя: клиент сотрудника назван по lid. Путь в схеме есть, но
// LegalPersonResource создание не разрешает (нет InsertInterface) — 403
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => [
            'credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']],
            'employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']],
        ],
    ],
    'included' => [
        ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'ivan@example.test', 'password' => 'secret']],
        [
            'type' => 'employee',
            'lid' => 'e1',
            'attributes' => ['first_name' => 'Ivan', 'last_name' => 'Petrov'],
            'relationships' => ['legal-person' => ['data' => ['type' => 'legal-person', 'lid' => 'p1']]],
        ],
        ['type' => 'legal-person', 'lid' => 'p1', 'attributes' => ['name' => 'New client']],
    ],
];

echo "== 7. POST /accounts: the employee names a NEW legal-person\n";
$schema = getAccountSchema();
try {
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    validate(validation: AccountInsertValidation::class, operation: $statement, container: $container);
    echo getOperationTree(operation: $statement);
} catch (InvalidDocumentException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n";
}

// =====================================================================================================================
// Запрос 8. PATCH /accounts/101: идентификатор из адреса — у корня схемы. Документ меняет аккаунт, его сотрудника 7
// (ссылка OneToOne + ресурс в included — изменение цели, пункт 26) и логин (ребёнок по владению + ресурс в included).
// Контроллер: строка адреса → id → схема с id → разбор. Проверка правил здесь не вызывается: схема работает и без неё
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'id' => '101',
        'attributes' => ['time_zone' => 'Europe/Vilnius'],
        'relationships' => [
            'credential' => ['data' => ['type' => 'credential', 'id' => '101']],
            'employee' => ['data' => ['type' => 'employee', 'id' => '7']],
        ],
    ],
    'included' => [
        ['type' => 'credential', 'id' => '101', 'attributes' => ['password' => 'new secret']],
        ['type' => 'employee', 'id' => '7', 'attributes' => ['last_name' => 'Petrova']],
    ],
];

echo "\n== 8. PATCH /accounts/101: the account, its credential and its employee\n", json_encode($document), "\n";
try {
    $schema = getAccountUpdateSchema(account_id: getAddressId(resource: AccountResource::class, id: '101'));
    $statement = new SchemaUpdateDocumentParser()->parse(document: $document, schema: $schema);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 9. Тот же адрес, формы без included: сотрудник 8 — новое значение ссылки (в references), логин 101 —
// «оставить как есть» (KeepOperation)
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'id' => '101',
        'relationships' => [
            'credential' => ['data' => ['type' => 'credential', 'id' => '101']],
            'employee' => ['data' => ['type' => 'employee', 'id' => '8']],
        ],
    ],
];

echo "== 9. PATCH /accounts/101: another employee by reference, the credential kept\n", json_encode($document), "\n";
try {
    $schema = getAccountUpdateSchema(account_id: getAddressId(resource: AccountResource::class, id: '101'));
    $statement = new SchemaUpdateDocumentParser()->parse(document: $document, schema: $schema);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 10. Адрес и документ называют разные ресурсы: PATCH /accounts/102 с data.id = 101 — 409
// =====================================================================================================================

echo "== 10. PATCH /accounts/102 with the document of account 101\n";
try {
    $schema = getAccountUpdateSchema(account_id: getAddressId(resource: AccountResource::class, id: '102'));
    $statement = new SchemaUpdateDocumentParser()->parse(document: $document, schema: $schema);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 11. Неканонический идентификатор в адресе: PATCH /accounts/0101 — такого адреса нет, 404; до схемы и
// разбора дело не доходит
// =====================================================================================================================

echo "== 11. PATCH /accounts/0101\n";
try {
    $schema = getAccountUpdateSchema(account_id: getAddressId(resource: AccountResource::class, id: '0101'));
    $statement = new SchemaUpdateDocumentParser()->parse(document: $document, schema: $schema);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 12. Путь, которого нет в схеме адреса: PATCH /accounts/101 называет temporary-account. Ресурс аккаунта эту
// связь объявляет, схема изменения — нет: 400
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'id' => '101',
        'relationships' => ['temporary-account' => ['data' => null]],
    ],
];

echo "== 12. PATCH /accounts/101: temporary-account is not in the schema of this address\n";
try {
    $schema = getAccountUpdateSchema(account_id: getAddressId(resource: AccountResource::class, id: '101'));
    $statement = new SchemaUpdateDocumentParser()->parse(document: $document, schema: $schema);
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n";
}

// =====================================================================================================================
// Запрос 13. Вложенный адрес изменения, как работал RoutePath: PATCH /accounts/101/api-keys/5. Узлы с id — цепочка
// адреса; data — последний из них (ключ 5), аккаунт 101 — предок и в документе не участвует
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'api-key',
        'id' => '5',
        'attributes' => ['name' => 'Renamed key'],
    ],
];

echo "\n== 13. PATCH /accounts/101/api-keys/5\n", json_encode($document), "\n";
try {
    $schema = getApiKeyUpdateSchema(
        account_id: getAddressId(resource: AccountResource::class, id: '101'),
        api_key_id: getAddressId(resource: ApiKeyResource::class, id: '5'),
    );
    $statement = new SchemaUpdateDocumentParser()->parse(document: $document, schema: $schema);
    echo 'ancestors: ', getAncestorLine(ancestors: getAddress(schema: $schema, method: AbstractResource::UPDATE)['ancestors']), "\n";
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 14. Тот же адрес, документ назван аккаунтом: data — ключ, а не аккаунт — 400 по типу
// =====================================================================================================================

echo "== 14. PATCH /accounts/101/api-keys/5 with a document of the account\n";
try {
    $schema = getApiKeyUpdateSchema(
        account_id: getAddressId(resource: AccountResource::class, id: '101'),
        api_key_id: getAddressId(resource: ApiKeyResource::class, id: '5'),
    );
    $statement = new SchemaUpdateDocumentParser()->parse(
        document: ['data' => ['type' => 'account', 'id' => '5', 'attributes' => ['time_zone' => 'Europe/Riga']]],
        schema: $schema,
    );
    echo getOperationTree(operation: $statement), "\n";
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Запрос 15. Вложенный адрес создания: POST /accounts/101/api-keys. Та же форма схемы, что у PATCH /accounts/101 с
// вложенными ключами, — какой узел data, говорит операция: у создания это первый узел без id
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'api-key',
        'attributes' => ['name' => 'New key'],
    ],
];

echo "== 15. POST /accounts/101/api-keys\n", json_encode($document), "\n";
try {
    $schema = getApiKeyInsertSchema(account_id: getAddressId(resource: AccountResource::class, id: '101'));
    $statement = new SchemaInsertDocumentParser()->parse(document: $document, schema: $schema);
    echo 'ancestors: ', getAncestorLine(ancestors: getAddress(schema: $schema, method: AbstractResource::INSERT)['ancestors']), "\n";
    echo getOperationTree(operation: $statement);
} catch (InvalidDocumentException|ResourceNotFoundException $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n";
}
