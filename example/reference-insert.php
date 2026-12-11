<?php

/**
 * ПРОТОТИП (один файл, `src` не тронут, SQLite в памяти): создание ресурса вместе с НОВОЙ целью его ссылки по
 * внешнему ключу — пункт 29 документа Trackpoint. `POST /accounts`: аккаунт, его логин, новый сотрудник и водитель
 * этого сотрудника одним документом.
 *
 * Проблема: ключ цели ссылки лежит на стороне владельца (`account_employee.employee_id`), значит цель должна
 * существовать до него. Порядок «владелец, затем дети по владению» этого не даёт, и парсер отклоняет `lid` у ссылки:
 * 400 `employee refers to an existing resource`.
 *
 * Решения (2026-12-11):
 *  - цель ссылки со своими детьми пишется ПЕРВОЙ, затем владелец со своими; идентификатор цели подставляется в
 *    операцию владельца как обычная ссылка. Смысл: ресурсы пишут себя сами (`insert()`), и владельцу всё равно, был
 *    сотрудник только что создан или клиент прислал идентификатор существующего, — код один;
 *  - только создание владельца (`POST`): в `PATCH` `lid` у ссылки остаётся 400;
 *  - пока только `OneToOne`: у `ManyToOne` цель общая, создавать её попутно нельзя.
 *
 *              InsertReferenceJoin employee
 *                 /\
 *                /  \
 *               /    \
 *              /      \
 *             / \    / \
 *            /   \  /   \
 *     Employee Driver Account Credential
 *       (1)     (2)    (3)      (4)
 *
 * Новое — один узел плана и его исполнитель (имена мои, не утверждены):
 *
 *     InsertReferenceJoinNode(name, relation, owner, target) → InsertReferenceJoinWriter
 *
 * Места ресурсов и связи по владению — узлы и исполнители `src` (`WriteOperationNode`, `WriteJoinNode`).
 *
 * МЕХАНИЗМ ПЕРЕНЕСЁН В `src` (2026-12-11): правило парсера — `WriteDocumentParser::getReferenceInsert()`, узел —
 * `Plan\Insert\InsertReferenceJoinNode`, исполнитель — `Executor\Insert\InsertReferenceJoinWriter`, тесты —
 * `test/ReferenceInsert`. Файл остался со своими локальными копиями узла, исполнителя и планировщика и с деревом
 * операций, написанным руками (когда он писался, парсер `src` такой документ отклонял: 400 `employee refers to an
 * existing resource`); шаг 1 теперь печатает `accepted`. Правило: у НОВОГО владельца ссылка `OneToOne` с
 * `{type, lid}` и ресурсом в `included` — не ссылка (`references`), а создание цели (`InsertOperation` цели в
 * связях, как у ребёнка по владению).
 *
 * Что стоит знать:
 *  - отказ владельца (значение, правило) приходит, когда цель и её дети уже записаны: базу откатывает транзакция
 *    вызывающего, внешние действия `insert()` цели — нет;
 *  - владелец видит новую цель как ссылку (`references->getId('employee')`), а не как ребёнка
 *    (`hasChildren('employee')` — false): операция цели из его связей убрана, чтобы её не записали второй раз;
 *  - клиент не узнаёт идентификатор созданной цели: наверх идут только ключи корня;
 *  - два ресурса, которым нужны ключи друг друга, так не создать.
 *
 * Запросы печатаются по порядку выполнения, каждый начинается с имени метода ресурса, который его выполнил;
 * библиотека здесь своих запросов не делает.
 *
 * Запуск: php example/reference-insert.php
 */

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\ReferenceInsert;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\LocalIdentity;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use LogicException;
use PDO;
use PDOStatement;

require __DIR__ . '/../vendor/autoload.php';

// =====================================================================================================================
// Сущности: пять таблиц. Ссылка аккаунта на сотрудника лежит в таблице-посреднике `account_employee`
// =====================================================================================================================

final class EmployeeEntity extends DatabaseEntitySource
{
    public const array TABLE = ['employee'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

final class DriverEntity extends DatabaseEntitySource
{
    public const array TABLE = ['driver'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string EMPLOYEE_ID = 'employee_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LICENSE = 'license';
}

final class AccountEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string TIME_ZONE = 'time_zone';
}

/**
 * Таблица-посредник: `account_id` — колонка соединения с `account` (в модель ресурса не входит), `employee_id` —
 * колонка ссылки на сотрудника.
 */
final class AccountEmployeeEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account_employee'];

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string EMPLOYEE_ID = 'employee_id';
}

final class CredentialEntity extends DatabaseEntitySource
{
    public const array TABLE = ['credential'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';
}

// =====================================================================================================================
// Ресурсы: каждый пишет себя сам (`InsertInterface`); в приложении метод вызывает use case, здесь SQL прямо в нём
// =====================================================================================================================

/**
 * Сотрудник: цель ссылки аккаунта. О аккаунте ничего не знает.
 */
#[ResourceAttribute('id', column: EmployeeEntity::ID)]
#[ResourceAttribute('name', column: EmployeeEntity::NAME, required: self::INSERT)]
final class EmployeeResource extends AbstractResource implements InsertInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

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

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            // владение: driver.employee_id → employee.id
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

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $employee = $this->pdo->prepare('/* EmployeeResource::insert */ insert into employee (name) values (:name) returning id');
        $employee->execute(['name' => $operation->attributes->getString('name')]);

        return [EmployeeEntity::ID => (int) $employee->fetchColumn()];
    }
}

/**
 * Водитель: ребёнок сотрудника по владению, ключ сотрудника получает в `$link`.
 */
#[ResourceAttribute('id', column: DriverEntity::ID)]
#[ResourceAttribute('license', column: DriverEntity::LICENSE, required: self::INSERT)]
final class DriverResource extends AbstractResource implements InsertInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'driver';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return DriverEntity::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $driver = $this->pdo->prepare(
            '/* DriverResource::insert */ insert into driver (employee_id, license) values (:employee_id, :license) returning id',
        );
        $driver->execute([
            'employee_id' => $link[DriverEntity::EMPLOYEE_ID],
            'license' => $operation->attributes->getString('license'),
        ]);

        return [DriverEntity::ID => (int) $driver->fetchColumn()];
    }
}

/**
 * Аккаунт: владелец ссылки `employee` и ребёнка `credential`. Его `insert()` один для существующего сотрудника и для
 * только что созданного: в обоих случаях он читает идентификатор из `references`.
 */
#[ResourceAttribute('id', column: AccountEntity::ID)]
#[ResourceAttribute('time_zone', column: AccountEntity::TIME_ZONE, required: self::INSERT)]
final class AccountResource extends AbstractResource implements InsertInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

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
            // ссылка: account_employee.employee_id → employee.id
            'employee' => new OneToOne(
                resource: EmployeeResource::class,
                relation: [AccountEmployeeEntity::EMPLOYEE_ID, EmployeeEntity::ID],
            ),
            // владение: credential.account_id → account.id
            'credential' => new OneToOne(
                resource: CredentialResource::class,
                relation: [AccountEntity::ID, CredentialEntity::ACCOUNT_ID],
            ),
        ];
    }

    public static function getModel(): Join
    {
        return new LeftJoin(
            left: AccountEntity::class,
            right: AccountEmployeeEntity::class,
            relation: [AccountEntity::ID, AccountEmployeeEntity::ACCOUNT_ID],
        );
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $time_zone = $operation->attributes->getString('time_zone');
        if (!\in_array($time_zone, timezone_identifiers_list(), true)) {
            throw new InvalidAttributeException(
                attribute: 'time_zone',
                detail: "unknown time zone {$time_zone}",
            );
        }

        $account = $this->pdo->prepare('/* AccountResource::insert */ insert into account (time_zone) values (:time_zone) returning id');
        $account->execute(['time_zone' => $time_zone]);
        $id = (int) $account->fetchColumn();

        // Сотрудник — новый или существующий — приходит одинаково: ссылкой с идентификатором
        if ($operation->references->has('employee') && $operation->references->getId('employee') !== null) {
            $this->pdo
                ->prepare('/* AccountResource::insert */ insert into account_employee (account_id, employee_id) values (:account_id, :employee_id)')
                ->execute(['account_id' => $id, 'employee_id' => $operation->references->getId('employee')]);
        }

        return [AccountEntity::ID => $id];
    }
}

/**
 * Логин аккаунта: ребёнок по владению.
 */
#[ResourceAttribute('id', column: CredentialEntity::ID)]
#[ResourceAttribute('login', column: CredentialEntity::LOGIN, required: self::INSERT)]
final class CredentialResource extends AbstractResource implements InsertInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'credential';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return CredentialEntity::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $credential = $this->pdo->prepare(
            '/* CredentialResource::insert */ insert into credential (account_id, login) values (:account_id, :login) returning id',
        );
        $credential->execute([
            'account_id' => $link[CredentialEntity::ACCOUNT_ID],
            'login' => $operation->attributes->getString('login'),
        ]);

        return [CredentialEntity::ID => (int) $credential->fetchColumn()];
    }
}

// =====================================================================================================================
// Новый узел плана и его исполнитель — кандидаты в `Plan\Insert` и `Executor\Insert`
// =====================================================================================================================

/**
 * Узел плана: создание ресурса места вместе с новой целью его связи-ссылки. Сначала `target` (цель со своими
 * детьми), затем `owner` (ресурс места со своими детьми) — ключ цели лежит на стороне владельца. Только форма,
 * значений нет.
 *
 * Неизменяемый, без состояния.
 */
final readonly class InsertReferenceJoinNode
{
    /**
     * @param string                                               $name     имя связи у ресурса места (`employee`)
     * @param array{0: string, 1: string}                          $relation [колонка ссылки у ресурса места, первичный ключ цели]
     * @param InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode $owner  место владельца, возможно под узлами его связей
     * @param InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode $target место цели, возможно под узлами её связей
     */
    public function __construct(
        public string $name,
        public array $relation,
        public InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode $owner,
        public InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode $target,
    ) {}
}

/**
 * Исполнитель `InsertReferenceJoinNode`. Сам в базу не пишет.
 *
 * Поток: операция ресурса места с операцией новой цели в связи `name` → `target` (без привязки: `$link` пуст) →
 * ключи цели → идентификатор цели — в ссылки ресурса места → `owner` (с привязкой `$link` места) → ключи ресурса
 * места наверх. В связи нет новой цели (ссылка на существующий ресурс или её нет вовсе) — операция идёт в `owner`
 * как есть.
 *
 * Порядок обратный `WriteJoinWriter`: там владелец даёт ключ детям, здесь цель даёт ключ владельцу. Отказ места
 * владельца приходит, когда цель уже записана: её отменяет откат транзакции вызывающего.
 */
final readonly class InsertReferenceJoinWriter implements PushExecutorInterface
{
    /**
     * @param array{0: string, 1: string} $relation
     */
    public function __construct(
        private string $name,
        private array $relation,
        private PushExecutorInterface $owner,
        private PushExecutorInterface $target,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $child = $operation->getRelationship(name: $this->name)?->children[0] ?? null;
        if (!$operation instanceof InsertOperation || !$child instanceof InsertOperation) {
            return $this->owner->push($operation, $link);
        }
        // 1. Цель: у неё нет родителя — привязки нет
        $keys = $this->target->push($child, []);
        $target_id = $keys[$this->relation[1]] ?? throw new LogicException("No key {$this->relation[1]} of the target of {$this->name}");

        // 2. Владелец: новая цель для него — обычная ссылка
        return $this->owner->push(self::getReferencedOperation(operation: $operation, name: $this->name, id: (int) $target_id), $link);
    }

    /**
     * Копия операции владельца: связь `name` — ссылка на созданную цель, операции цели в связях больше нет (её уже
     * записали).
     */
    private static function getReferencedOperation(InsertOperation $operation, string $name, int $id): InsertOperation
    {
        return new InsertOperation(
            resource: $operation->resource,
            identity: $operation->identity,
            attributes: $operation->attributes,
            references: new ReferenceValues(
                values: [
                    ...$operation->references->toArray(),
                    $name => new PersistentIdentity(
                        id: $id,
                    ),
                ],
            ),
            relationships: array_diff_key($operation->relationships, [$name => true]),
        );
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'target' => $this->target->explain(),
            'owner' => $this->owner->explain(),
        ];
    }
}

/**
 * Планировщик прототипа: дерево операций вставки → узлы плана. Заменяет здесь `Plan\Write\WritePlanner::getPlace()`
 * и умеет только нужное прототипу: вставку (`InsertOperation`) ресурсов, которые пишут себя сами
 * (`InsertInterface`), связи по владению «к одному» и связь-ссылку `OneToOne` с новой целью.
 */
final class ReferenceInsertPlanner
{
    /**
     * @param class-string<AbstractResource> $resource   ресурс места
     * @param list<WriteOperation>           $operations операции этого места
     */
    public function plan(string $resource, array $operations): InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode
    {
        if (array_any($operations, static fn(WriteOperation $operation): bool => !$operation instanceof InsertOperation)) {
            // Граница: новая цель ссылки — только при создании владельца
            throw new LogicException("{$resource}: a new target of a reference is created only together with its owner");
        }
        if (!is_a($resource, InsertInterface::class, true) || !$resource::isMethodAllowed(AbstractResource::INSERT)) {
            throw new LogicException("{$resource}: the prototype plans only resources with INSERT and their own insert()");
        }

        // Место ресурса: одна ветвь add, и это лист — ресурс пишет себя сам
        $place = new WriteOperationNode(
            resource: $resource,
            add: new ManualInsertResourceNode(
                resource: $resource,
            ),
            update: null,
            keep: null,
            remove: null,
        );

        // Связи ресурса в порядке объявления; в плане остаются только те, по которым в операциях есть дети
        $references = [];
        foreach ($resource::getRelationships() as $name => $relationship) {
            $name = (string) $name;
            $children = [];
            foreach ($operations as $operation) {
                array_push($children, ...($operation->getRelationship(name: $name)?->children ?? []));
            }
            if ($children === []) {
                continue;
            }
            /** @var array{0: string, 1: string} $relation */
            $relation = $relationship->relation;
            $child = $this->plan(resource: $relationship->resource, operations: $children);

            // Владение: ключ владельца идёт вниз, к ребёнку — узел src
            if ($relation[0] === $resource::getPrimaryKeyColumnName()) {
                if (!$child instanceof WriteJoinNode && !$child instanceof WriteOperationNode) {
                    throw new LogicException("{$resource}::{$name}: the prototype does not put a new reference target under an owned child");
                }
                $place = new WriteJoinNode(
                    name: $name,
                    relation: $relation,
                    parent: $place,
                    child: $child,
                );
                continue;
            }

            // Ссылка с новой целью. Граница: только 1:1 — на цель «многие к одному» ссылаются многие
            if ($relation[1] !== $relationship->resource::getPrimaryKeyColumnName() || !$relationship instanceof OneToOne) {
                throw new LogicException("{$resource}::{$name}: a new target is created only through a OneToOne reference");
            }
            $references[$name] = [$relation, $child];
        }

        // Узлы ссылок — над всем местом владельца: цель пишется раньше владельца и раньше его детей
        foreach ($references as $name => [$relation, $target]) {
            $place = new InsertReferenceJoinNode(
                name: $name,
                relation: $relation,
                owner: $place,
                target: $target,
            );
        }

        return $place;
    }
}

/**
 * Дерево исполнителей по плану: новый узел — здесь, остальное — сборщиком `src`.
 */
function build(InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode $plan, WriterBuilder $builder): PushExecutorInterface
{
    if (!$plan instanceof InsertReferenceJoinNode) {
        return $builder->build(plan: $plan);
    }

    return new InsertReferenceJoinWriter(
        name: $plan->name,
        relation: $plan->relation,
        owner: build(plan: $plan->owner, builder: $builder),
        target: build(plan: $plan->target, builder: $builder),
    );
}

/**
 * План деревом строк: сверху вниз — порядок выполнения.
 */
function getPlanTree(InsertReferenceJoinNode|WriteJoinNode|WriteOperationNode $plan, string $indent = ''): string
{
    if ($plan instanceof WriteOperationNode) {
        return "{$indent}WriteOperationNode {$plan->resource::getType()}: add = ManualInsertResourceNode\n";
    }
    if ($plan instanceof InsertReferenceJoinNode) {
        return "{$indent}InsertReferenceJoinNode {$plan->name} [{$plan->relation[0]} <- {$plan->relation[1]}]\n"
            . "{$indent}  1. target:\n" . getPlanTree(plan: $plan->target, indent: "{$indent}     ")
            . "{$indent}  2. owner:\n" . getPlanTree(plan: $plan->owner, indent: "{$indent}     ");
    }
    if (!$plan->parent instanceof WriteJoinNode && !$plan->parent instanceof WriteOperationNode) {
        throw new LogicException('The prototype prints only its own plans');
    }
    if (!$plan->child instanceof WriteJoinNode && !$plan->child instanceof WriteOperationNode) {
        throw new LogicException('The prototype prints only its own plans');
    }

    return "{$indent}WriteJoinNode {$plan->name} [{$plan->relation[0]} -> {$plan->relation[1]}]\n"
        . "{$indent}  1. parent:\n" . getPlanTree(plan: $plan->parent, indent: "{$indent}     ")
        . "{$indent}  2. child:\n" . getPlanTree(plan: $plan->child, indent: "{$indent}     ");
}

/**
 * Запрос, который печатает свой текст при выполнении (`PDO::ATTR_STATEMENT_CLASS`).
 */
final class PrintedStatement extends PDOStatement
{
    public static int $number = 0;

    protected function __construct() {}

    #[\Override]
    public function execute(?array $params = null): bool
    {
        self::$number++;
        echo '  ', self::$number, '. ', $this->queryString, '  ', json_encode($params ?? []), "\n";

        return parent::execute($params);
    }
}

/**
 * Строки всех таблиц одной строкой на таблицу — чтобы видеть, что записано.
 */
function getRows(PDO $pdo): string
{
    $lines = [];
    foreach (['employee', 'driver', 'account', 'account_employee', 'credential'] as $table) {
        $lines[] = "    {$table}: " . json_encode($pdo->query("select * from {$table}")->fetchAll(PDO::FETCH_ASSOC));
    }

    return implode("\n", $lines);
}

/**
 * Один `POST /accounts`: дерево операций → планировщик прототипа → дерево исполнителей → выполнение в транзакции,
 * которая откатывается (следующий запрос видит те же данные).
 */
function post(PDO $pdo, WriterBuilder $builder, string $title, InsertOperation $statement): void
{
    echo "\n== {$title}\n";
    $plan = new ReferenceInsertPlanner()->plan(resource: AccountResource::class, operations: [$statement]);
    echo getPlanTree(plan: $plan);

    $tree = build(plan: $plan, builder: $builder);
    PrintedStatement::$number = 0;
    $pdo->beginTransaction();
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PrintedStatement::class]);
    try {
        $keys = new WriteRootWriter(
            root: $tree,
            statements: [$statement],
            route: null,
        )->execute();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        echo 'keys: ', json_encode($keys), "\n";
        echo "rows in the transaction:\n", getRows(pdo: $pdo), "\n";
    } catch (JsonApiExceptionInterface $exception) {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        echo 'error: ', json_encode($exception->toError()), "\n";
    } finally {
        $pdo->rollBack();
    }
    echo "rows after the rollback:\n", getRows(pdo: $pdo), "\n";
}

/**
 * Дерево операций, которое парсер должен выдать по новому правилу: аккаунт с логином (ребёнок по владению) и НОВЫМ
 * сотрудником с водителем. Сотрудник лежит в `relationships`, как ребёнок; в `references` его нет.
 */
function getStatement(string $time_zone): InsertOperation
{
    return new InsertOperation(
        resource: AccountResource::class,
        identity: null,
        attributes: new AttributeValues(
            values: ['time_zone' => $time_zone],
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
                            values: ['name' => 'Ivan Petrov'],
                        ),
                        references: new ReferenceValues(),
                        relationships: [
                            'driver' => new RelationshipOperation(
                                replace: false,
                                children: [
                                    new InsertOperation(
                                        resource: DriverResource::class,
                                        identity: new LocalIdentity(
                                            lid: 'd1',
                                        ),
                                        attributes: new AttributeValues(
                                            values: ['license' => 'AB123456'],
                                        ),
                                        references: new ReferenceValues(),
                                        relationships: [],
                                    ),
                                ],
                            ),
                        ],
                    ),
                ],
            ),
            'credential' => new RelationshipOperation(
                replace: false,
                children: [
                    new InsertOperation(
                        resource: CredentialResource::class,
                        identity: new LocalIdentity(
                            lid: 'c1',
                        ),
                        attributes: new AttributeValues(
                            values: ['login' => 'ivan'],
                        ),
                        references: new ReferenceValues(),
                        relationships: [],
                    ),
                ],
            ),
        ],
    );
}

// =====================================================================================================================
// База и сборщик
// =====================================================================================================================

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('pragma foreign_keys = on');
$pdo->exec('create table employee (id integer primary key, name text not null)');
$pdo->exec('create table driver (id integer primary key, employee_id integer not null unique references employee (id), license text not null)');
$pdo->exec('create table account (id integer primary key, time_zone text not null)');
$pdo->exec('create table account_employee (account_id integer not null unique references account (id), employee_id integer not null unique references employee (id))');
$pdo->exec('create table credential (id integer primary key, account_id integer not null unique references account (id), login text not null)');
$pdo->exec("insert into employee (id, name) values (5, 'Anna Existing')");

AccountResource::validate();
EmployeeResource::validate();
DriverResource::validate();
CredentialResource::validate();

$builder = new WriterBuilder(
    pdo: $pdo,
    lock: false,
    container: new ArrayContainer(
        services: [
            new AccountResource(
                pdo: $pdo,
            ),
            new EmployeeResource(
                pdo: $pdo,
            ),
            new DriverResource(
                pdo: $pdo,
            ),
            new CredentialResource(
                pdo: $pdo,
            ),
        ],
    ),
);

// =====================================================================================================================
// 1. Документ клиента и парсер `src`: до переноса механизма `lid` у ссылки был 400, теперь документ принимается
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'attributes' => ['time_zone' => 'Europe/Riga'],
        'relationships' => [
            'employee' => ['data' => ['type' => 'employee', 'lid' => 'e1']],
            'credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']],
        ],
    ],
    'included' => [
        [
            'type' => 'employee',
            'lid' => 'e1',
            'attributes' => ['name' => 'Ivan Petrov'],
            'relationships' => ['driver' => ['data' => ['type' => 'driver', 'lid' => 'd1']]],
        ],
        ['type' => 'driver', 'lid' => 'd1', 'attributes' => ['license' => 'AB123456']],
        ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'ivan']],
    ],
];

echo "== 1. POST /accounts, the parser of src\n", json_encode($document), "\n";
try {
    new InsertDocumentParser()->parse(document: $document, schema: DeclaredSchema::of(resource: AccountResource::class));
    echo "accepted\n";
} catch (InvalidDocumentException $exception) {
    echo json_encode($exception->toError()), "\n";
}

// =====================================================================================================================
// 2. Тот же документ с деревом операций по новому правилу: сотрудник, водитель, аккаунт, логин
// =====================================================================================================================

post(
    pdo: $pdo,
    builder: $builder,
    title: '2. POST /accounts with a NEW employee and its driver',
    statement: getStatement(time_zone: 'Europe/Riga'),
);

// =====================================================================================================================
// 3. Существующий сотрудник по id: документ разбирает сегодняшний парсер, узла ссылки в плане нет, а insert()
// аккаунта — тот же самый
// =====================================================================================================================

$existing = new InsertDocumentParser()->parse(
    document: [
        'data' => [
            'type' => 'account',
            'attributes' => ['time_zone' => 'Europe/Riga'],
            'relationships' => [
                'employee' => ['data' => ['type' => 'employee', 'id' => '5']],
                'credential' => ['data' => ['type' => 'credential', 'lid' => 'c1']],
            ],
        ],
        'included' => [
            ['type' => 'credential', 'lid' => 'c1', 'attributes' => ['login' => 'anna']],
        ],
    ],
    schema: DeclaredSchema::of(resource: AccountResource::class),
);
post(
    pdo: $pdo,
    builder: $builder,
    title: '3. POST /accounts with the EXISTING employee 5',
    statement: $existing[0],
);

// =====================================================================================================================
// 4. Отказ владельца: значение аккаунта не принято, когда сотрудник и водитель уже записаны, — их откатывает
// транзакция вызывающего
// =====================================================================================================================

post(
    pdo: $pdo,
    builder: $builder,
    title: '4. POST /accounts with a NEW employee, the account refuses its time zone',
    statement: getStatement(time_zone: 'Mars/Olympus'),
);
