<?php

/**
 * ПРОТОТИП (один файл, `src` не тронут): проверка документа записи правилом приложения — шаг, который описан узлом
 * плана, а назначает его контроллер (этап 1 пункта 29 документа с предложениями: общая проверка нескольких ресурсов
 * одного документа ДО первой записи).
 *
 *     php example/validation-middleware.php
 *
 * Задача: `POST /accounts` создаёт аккаунт вместе с тем, что в него входит. Вид аккаунта клиент не присылает — он
 * следует из состава документа: есть `temporary-account` — аккаунт временный. Правило сценария: у временного аккаунта
 * не может быть сотрудника. Ресурсы `account`, `temporary-account` и `employee` друг о друге не знают и правило
 * никому из них не принадлежит — оно принадлежит сценарию «создание аккаунта», то есть адресу.
 *
 * Решение прототипа — ОДИН узел плана и ОДИН исполнитель:
 *  - проверяющий — любой вызываемый код приложения с сигнатурой `(WriteOperation $operation): void`: получает
 *    корневую операцию со всем поддеревом и отказывает исключением `WriteValidationException`. Интерфейса нет;
 *  - `ValidationMiddlewareNode(validation, input)` — узел плана НАД корнем записи: имя класса с методом `__invoke()`
 *    (объект берётся из контейнера зависимостей) ЛИБО готовое замыкание (`validateAccountKind(...)`). Его ставит НЕ
 *    планировщик, а контроллер — оборачивает готовый план. Несколько проверок — узел в узле;
 *  - `ValidationMiddlewareWriter` — исполнитель: проверяющий по ВСЕМ корневым операциям, и только потом `input`.
 *    Вложенные узлы отрабатывают раньше корня записи, поэтому отказ любой проверки не оставляет в базе ничего и ни
 *    один `insert()` ресурса не вызван.
 *
 * Запросы 1–3 идут через парсер и планировщик `src` как есть. Запрос 4 — документ второго этапа (новый сотрудник по
 * `lid` у ссылки): сегодняшний парсер его отклоняет, поэтому дерево операций написано руками и выполняется только
 * сам проверяющий — плана и записи для такого документа ещё нет.
 *
 * В запросе 3 назначены две проверки в обеих формах: класс и функция.
 *
 * Мои решения, не подтверждены: все имена; в узле — имя класса или `Closure` (другие виды callable приводятся к нему
 * записью `f(...)`); имя исключения; отказ — 400 `invalid-document` с `meta: {type}`; проверяющий получает
 * только корневую операцию; узел стоит над `WriteRootNode`, поэтому проверки идут раньше проверки родителя маршрута
 * (маршрута здесь нет).
 */

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\ValidationMiddleware;

use Closure;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\LocalIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use LogicException;
use PDO;
use Psr\Container\ContainerInterface;
use RuntimeException;

require __DIR__ . '/../vendor/autoload.php';

// =====================================================================================================================
// Описание: три таблицы, три ресурса. Все три записывает движок, своего кода у ресурсов нет
// =====================================================================================================================

final class EmployeeEntity extends DatabaseEntitySource
{
    public const array TABLE = ['employee'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string FIRST_NAME = 'first_name';

    #[EntityAttribute(type: self::STRING)]
    public const string LAST_NAME = 'last_name';
}

final class AccountEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string LANGUAGE = 'language';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: EmployeeEntity::class, nullable: true)]
    public const string EMPLOYEE_ID = 'employee_id';
}

/**
 * Данные временного аккаунта: первичный ключ — идентификатор аккаунта.
 */
final class TemporaryAccountEntity extends DatabaseEntitySource
{
    public const array TABLE = ['temporary_account'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

#[ResourceAttribute('id', column: EmployeeEntity::ID)]
#[ResourceAttribute('first_name', column: EmployeeEntity::FIRST_NAME, required: self::INSERT)]
#[ResourceAttribute('last_name', column: EmployeeEntity::LAST_NAME, required: self::INSERT)]
final class EmployeeResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'employee';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return EmployeeEntity::class;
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

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return TemporaryAccountEntity::class;
    }
}

/**
 * Аккаунт. `employee` — ссылка по внешнему ключу (ключ сотрудника в строке аккаунта), `temporary-account` — потомок
 * по владению (ключ аккаунта в строке потомка). Правила об их сочетании в описании нет и быть не может: описание
 * говорит только, что с чем связано.
 */
#[ResourceAttribute('id', column: AccountEntity::ID)]
#[ResourceAttribute('language', column: AccountEntity::LANGUAGE, required: self::INSERT)]
final class AccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'employee' => new OneToOne(
                resource: EmployeeResource::class,
                relation: [AccountEntity::EMPLOYEE_ID, EmployeeEntity::ID],
            ),
            'temporary-account' => new OneToOne(
                resource: TemporaryAccountResource::class,
                relation: [AccountEntity::ID, TemporaryAccountEntity::ACCOUNT_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return AccountEntity::class;
    }
}

// =====================================================================================================================
// Новое в библиотеке: отказ проверки, один узел плана и один исполнитель
// =====================================================================================================================

/**
 * Отказ проверяющего (`ValidationMiddlewareNode`): документ разобран и по описанию ресурсов верен, но нарушает правило
 * приложения. Ошибка клиента 400; указателя нет — в дереве операций места документа не хранятся.
 */
final class WriteValidationException extends RuntimeException implements JsonApiExceptionInterface
{
    /**
     * @param string $type   тип ресурса JSON:API, к которому относится отказ
     * @param string $detail текст для клиента
     */
    public function __construct(
        public readonly string $type,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    #[\Override]
    public function getStatus(): int
    {
        return 400;
    }

    #[\Override]
    public function getReason(): ErrorReason
    {
        return ErrorReason::InvalidDocument;
    }

    #[\Override]
    public function getPointer(): ?string
    {
        return null;
    }

    #[\Override]
    public function toError(): array
    {
        return [
            'status' => '400',
            'title' => 'Bad Request',
            'detail' => $this->getMessage(),
            'meta' => ['type' => $this->type],
        ];
    }
}

/**
 * Проверка документа правилом приложения в плане записи — узел НАД корнем: проверяющий и то, что выполняется после
 * него. Узел ставит контроллер, оборачивая готовый план, — планировщик о проверках не знает. Несколько проверок —
 * узел в узле: внешний выполняется первым.
 *
 * Проверяющий — код приложения с сигнатурой `(WriteOperation $operation): void`, две формы:
 *  - имя класса с методом `__invoke()` — объект берётся из контейнера зависимостей при сборке дерева, зависимости
 *    конструктора доступны (например, чтение базы: при изменении вид аккаунта лежит в базе, а не в документе);
 *  - замыкание — вызывается как есть: `validateAccountKind(...)`, `$object->method(...)`. План с замыканием несёт
 *    объект, а не только форму, — такой план не сериализуется.
 *
 * Проверяющий вызывается один раз на каждую корневую операцию запроса, до первой записи, и получает её со всем
 * поддеревом: атрибуты, ссылки (`references`), операции связанных ресурсов (`relationships`). Отказ — исключение
 * `WriteValidationException`. Писать в базу и вызывать внешние действия он не должен: после отказа откатывать нечего.
 */
final readonly class ValidationMiddlewareNode
{
    /**
     * @param class-string|\Closure(WriteOperation): void $validation
     */
    public function __construct(
        public string|Closure $validation,
        public WriteRootNode|ValidationMiddlewareNode $input,
    ) {}
}

/**
 * Исполнитель `ValidationMiddlewareNode`. В базу сам не ходит.
 *
 * Поток: корневые операции запроса → проверяющий по каждой → прошли все — выполняется `input` (следующая проверка
 * либо корень записи), его ключи идут наверх как есть; отказ — `WriteValidationException`, `input` не вызывается:
 * и для списка ресурсов тоже ни один не записан.
 */
final readonly class ValidationMiddlewareWriter
{
    /**
     * @param \Closure(WriteOperation): void $validation
     * @param string                         $name       имя для `explain()`: класс проверяющего либо `closure`
     * @param list<WriteOperation>           $statements те же корневые операции, что получил корень записи
     */
    public function __construct(
        private Closure $validation,
        private string $name,
        private array $statements,
        private WriteRootWriter|ValidationMiddlewareWriter $input,
    ) {}

    /**
     * @return list<array<string, mixed>> ключи корневых ресурсов
     */
    public function execute(): array
    {
        foreach ($this->statements as $statement) {
            ($this->validation)($statement);
        }

        return $this->input->execute();
    }

    /**
     * @return array<string, mixed>
     */
    public function explain(): array
    {
        return [
            'node' => static::class,
            'validation' => $this->name,
            'input' => $this->input->explain(),
        ];
    }
}

/**
 * Дерево исполнителей по плану с проверками — то, что в `src` сделает `WriterBuilder::getRoot()`. Имя класса
 * проверяющего → объект из контейнера (как ресурсы), он обязан быть вызываемым; замыкание — как есть.
 *
 * @param list<WriteOperation> $statements
 */
function getRoot(
    WriteRootNode|ValidationMiddlewareNode $plan,
    array $statements,
    WriterBuilder $builder,
    ContainerInterface $container,
): WriteRootWriter|ValidationMiddlewareWriter {
    if ($plan instanceof WriteRootNode) {
        return $builder->getRoot(plan: $plan, statements: $statements);
    }
    $validation = $plan->validation instanceof Closure ? $plan->validation : $container->get($plan->validation);
    if (!is_callable($validation)) {
        throw new LogicException("{$plan->validation} has no __invoke() method");
    }

    return new ValidationMiddlewareWriter(
        validation: $validation(...),
        name: $plan->validation instanceof Closure ? 'closure' : $plan->validation,
        statements: $statements,
        input: getRoot(plan: $plan->input, statements: $statements, builder: $builder, container: $container),
    );
}

// =====================================================================================================================
// Приложение: правило сценария «создание аккаунта». Единственное место, которое знает про все три ресурса сразу
// =====================================================================================================================

/**
 * Вид создаваемого аккаунта следует из состава документа: есть новый `temporary-account` — аккаунт временный.
 * У временного аккаунта сотрудника нет — ни существующего (ссылка `{type, id}`), ни нового (ресурс по `lid`).
 */
final readonly class AccountInsertValidation
{
    public function __invoke(WriteOperation $operation): void
    {
        if (!$operation instanceof InsertOperation || $operation->getRelationship(name: 'temporary-account') === null) {
            return;
        }
        // Существующий сотрудник: связь-ссылка лежит в references
        $is_employee_referenced = $operation->references->has('employee') && $operation->references->getId('employee') !== null;
        // Новый сотрудник (документ второго этапа): его операция лежит в relationships, как у потомка
        $is_employee_inserted = $operation->getRelationship(name: 'employee') !== null;
        if ($is_employee_referenced || $is_employee_inserted) {
            throw new WriteValidationException(
                type: AccountResource::getType(),
                detail: 'a temporary account cannot have an employee',
            );
        }
    }
}

/**
 * То же, но функцией: вид аккаунта должен следовать из документа — нужен сотрудник или `temporary-account`.
 */
function validateAccountKind(WriteOperation $operation): void
{
    if (!$operation instanceof InsertOperation) {
        return;
    }
    $has_employee = $operation->references->has('employee') || $operation->getRelationship(name: 'employee') !== null;
    if (!$has_employee && $operation->getRelationship(name: 'temporary-account') === null) {
        throw new WriteValidationException(
            type: AccountResource::getType(),
            detail: 'an account needs an employee or a temporary-account',
        );
    }
}

/**
 * Строки трёх таблиц одной строкой на аккаунт — чтобы видеть, что записано.
 *
 * @return list<array<string, mixed>>
 */
function getRows(PDO $pdo): array
{
    return $pdo->query(
        'select a.id as account, a.language, a.employee_id as employee, t.name as temporary
           from account a left join temporary_account t on t.account_id = a.id
          order by a.id',
    )->fetchAll(PDO::FETCH_ASSOC);
}

// =====================================================================================================================
// Шаг 0. База и общие объекты. Проверяющий лежит в контейнере рядом с ресурсами
// =====================================================================================================================

$pdo = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('create table employee (id integer primary key, first_name text not null, last_name text not null)');
$pdo->exec('create table account (id integer primary key, language text not null, employee_id integer references employee (id))');
$pdo->exec('create table temporary_account (account_id integer primary key references account (id), name text not null)');
$pdo->exec("insert into employee (id, first_name, last_name) values (1, 'Anna', 'Old')");

AccountResource::validate();
TemporaryAccountResource::validate();
EmployeeResource::validate();

$container = new ArrayContainer(
    services: [
        new AccountResource(),
        new TemporaryAccountResource(),
        new EmployeeResource(),
        new AccountInsertValidation(),
    ],
);
$builder = new WriterBuilder(
    pdo: $pdo,
    lock: false,
    container: $container,
);
$route = DeclaredSchema::of(resource: AccountResource::class);

// =====================================================================================================================
// Запрос 1. Временный аккаунт без сотрудника — проверка проходит, движок пишет аккаунт и его потомка.
// Контроллер: разбор → план → УЗЕЛ ПРОВЕРКИ над планом → дерево исполнителей → выполнение
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['language' => 'lv'],
        'relationships' => ['temporary-account' => ['data' => ['type' => 'temporary-account', 'lid' => 't1']]],
    ],
    'included' => [
        ['type' => 'temporary-account', 'lid' => 't1', 'attributes' => ['name' => 'Carrier Ivanov']],
    ],
];

echo "== 1. POST /accounts: temporary account\n", json_encode($document), "\n";
$statements = new InsertDocumentParser()->parse(document: $document, schema: $route);
$plan = new ValidationMiddlewareNode(
    // Это и есть решение контроллера: какое правило у этого адреса
    validation: AccountInsertValidation::class,
    input: new WritePlanner()->plan(resource: AccountResource::class, statements: $statements, schema: $route),
);
$tree = getRoot(plan: $plan, statements: $statements, builder: $builder, container: $container);
echo 'tree:   ', json_encode($tree->explain(), JSON_UNESCAPED_SLASHES), "\n";
$pdo->beginTransaction();
try {
    $keys = $tree->execute();
    $pdo->commit();
    echo 'keys:   ', json_encode($keys), "\n";
} catch (WriteValidationException $exception) {
    $pdo->rollBack();
    echo 'error:  ', json_encode($exception->toError()), "\n";
}
echo 'rows:   ', json_encode(getRows(pdo: $pdo)), "\n\n";

// =====================================================================================================================
// Запрос 2. Временный аккаунт и ссылка на существующего сотрудника 1. По описанию ресурсов документ верен: парсер и
// планировщик его принимают. Отказывает проверка — до первого INSERT: строки после совпадают со строками до
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['language' => 'lv'],
        'relationships' => [
            'employee' => ['data' => ['type' => 'employee', 'id' => '1']],
            'temporary-account' => ['data' => ['type' => 'temporary-account', 'lid' => 't1']],
        ],
    ],
    'included' => [
        ['type' => 'temporary-account', 'lid' => 't1', 'attributes' => ['name' => 'Carrier Petrov']],
    ],
];

echo "== 2. POST /accounts: temporary account with employee 1\n", json_encode($document), "\n";
$statements = new InsertDocumentParser()->parse(document: $document, schema: $route);
$plan = new ValidationMiddlewareNode(
    validation: AccountInsertValidation::class,
    input: new WritePlanner()->plan(resource: AccountResource::class, statements: $statements, schema: $route),
);
$tree = getRoot(plan: $plan, statements: $statements, builder: $builder, container: $container);
$pdo->beginTransaction();
try {
    $keys = $tree->execute();
    $pdo->commit();
    echo 'keys:   ', json_encode($keys), "\n";
} catch (WriteValidationException $exception) {
    $pdo->rollBack();
    echo 'error:  ', json_encode($exception->toError()), "\n";
}
echo 'rows:   ', json_encode(getRows(pdo: $pdo)), "\n\n";

// =====================================================================================================================
// Запрос 3. Аккаунт сотрудника: ссылка на сотрудника 1, временного аккаунта нет. Две проверки в обеих формах, узел в узле:
// класс из контейнера и функция — обе его пропускают
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['language' => 'en'],
        'relationships' => ['employee' => ['data' => ['type' => 'employee', 'id' => '1']]],
    ],
];

echo "== 3. POST /accounts: account of employee 1\n", json_encode($document), "\n";
$statements = new InsertDocumentParser()->parse(document: $document, schema: $route);
$plan = new ValidationMiddlewareNode(
    validation: AccountInsertValidation::class,
    input: new ValidationMiddlewareNode(
        validation: validateAccountKind(...),
        input: new WritePlanner()->plan(resource: AccountResource::class, statements: $statements, schema: $route),
    ),
);
$tree = getRoot(plan: $plan, statements: $statements, builder: $builder, container: $container);
echo 'tree:   ', $tree->explain()['validation'], ' → ', $tree->explain()['input']['validation'], ' → ', $tree->explain()['input']['input']['node'], "\n";
$pdo->beginTransaction();
try {
    $keys = $tree->execute();
    $pdo->commit();
    echo 'keys:   ', json_encode($keys), "\n";
} catch (WriteValidationException $exception) {
    $pdo->rollBack();
    echo 'error:  ', json_encode($exception->toError()), "\n";
}
echo 'rows:   ', json_encode(getRows(pdo: $pdo)), "\n\n";

// =====================================================================================================================
// Запрос 4. Документ второго этапа: временный аккаунт и НОВЫЙ сотрудник по lid у ссылки. Сегодняшний парсер отвечает
// 400 раньше любого правила; дерево операций ниже — то, что он должен вернуть: сотрудник лежит в relationships, как
// потомок. Плана и записи для него ещё нет, поэтому вызывается только сам проверяющий
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['language' => 'lv'],
        'relationships' => [
            'employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']],
            'temporary-account' => ['data' => ['type' => 'temporary-account', 'lid' => 't1']],
        ],
    ],
    'included' => [
        ['type' => 'employee', 'lid' => 'e1', 'attributes' => ['first_name' => 'Ivan', 'last_name' => 'Petrov']],
        ['type' => 'temporary-account', 'lid' => 't1', 'attributes' => ['name' => 'Carrier Sidorov']],
    ],
];

echo "== 4. POST /accounts: temporary account with a NEW employee (stage 2 document)\n", json_encode($document), "\n";
try {
    new InsertDocumentParser()->parse(document: $document, schema: $route);
    echo "parser: accepted\n";
} catch (InvalidDocumentException $exception) {
    echo 'parser: ', json_encode($exception->toError()), "\n";
}

$statement = new InsertOperation(
    resource: AccountResource::class,
    identity: null,
    attributes: new AttributeValues(
        values: ['language' => 'lv'],
    ),
    references: new ReferenceValues(),
    relationships: [
        'employee' => new RelationshipOperation(
            replace: false,
            children: [
                new InsertOperation(
                    resource: EmployeeResource::class,
                    identity: new LocalIdentity(
                        lid: 'e1',
                    ),
                    attributes: new AttributeValues(
                        values: ['first_name' => 'Ivan', 'last_name' => 'Petrov'],
                    ),
                    references: new ReferenceValues(),
                    relationships: [],
                ),
            ],
        ),
        'temporary-account' => new RelationshipOperation(
            replace: false,
            children: [
                new InsertOperation(
                    resource: TemporaryAccountResource::class,
                    identity: new LocalIdentity(
                        lid: 't1',
                    ),
                    attributes: new AttributeValues(
                        values: ['name' => 'Carrier Sidorov'],
                    ),
                    references: new ReferenceValues(),
                    relationships: [],
                ),
            ],
        ),
    ],
);
try {
    $container->get(AccountInsertValidation::class)($statement);
    echo "check:  passed\n";
} catch (WriteValidationException $exception) {
    echo 'check:  ', json_encode($exception->toError()), "\n";
}
echo 'rows:   ', json_encode(getRows(pdo: $pdo)), "\n";
