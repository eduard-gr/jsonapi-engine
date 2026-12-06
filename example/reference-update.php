<?php

/**
 * ПРОТОТИП (один файл, `src` не тронут): изменение связанного 1:1 ресурса через связь, ключ которой лежит НЕ в
 * первичном ключе владельца (пункт 26 документа с предложениями). Только изменение (`PATCH`), и оба ресурса
 * изменяют себя сами — методом `update()`, который вызывает use case приложения (`Resource\UpdateInterface`).
 *
 *     php example/reference-update.php            # шаги и строки таблиц; запросы — в stderr
 *     php example/reference-update.php 2>sql.log  # запросы отдельно
 *
 * Задача: `PATCH /accounts/101` одним документом меняет настройки аккаунта и имя его сотрудника. Колонки
 * сотрудника в таблице `account` нет: аккаунт и сотрудника связывает таблица-посредник — учётные данные
 * (`account_credential.account_id`, `.employee_id`), поэтому связь `account.employee` объявлена от колонки
 * присоединённой сущности: `[account_credential.employee_id, employee.id]`. Для библиотеки это ссылка (как
 * `certificate.provider`), и ресурс из `included` она сегодня не принимает (шаг 2).
 *
 * Решение прототипа — два узла плана, написанные под эту операцию (существующие `WriteJoinNode` и
 * `WriteLinkedKeyNode` сюда не подходят: они требуют, чтобы `update()` аккаунта сам достал и вернул `employee_id`, то
 * есть чтобы use case знал о связи):
 *  - `EntityThrowIfNotRelatedNode` — проверка ДО любых изменений: аккаунт из адреса ссылается на сотрудника из
 *    документа. Проверяет библиотека одним `SELECT` по модели аккаунта (таблицу-посредника она берёт из
 *    `AccountResource::getModel()`); оба id известны из запроса заранее. Строки нет — ошибка 404, ни один `update()`
 *    не вызван;
 *  - `UpdateReferenceJoinNode` — два изменения подряд: ресурс места (аккаунт), затем цель ссылки (сотрудник).
 *    Привязки между ними нет и ключей друг от друга им не нужно: связь уже проверена. Порядок на данные не влияет,
 *    он зафиксирован, чтобы блокировки строк во всех запросах брались одинаково.
 * Use case'ы о связи ничего не знают: один меняет аккаунт, другой — сотрудника.
 *
 * Узлы ставит планировщик прототипа `ReferenceUpdatePlanner` (шаг 4): связь, у которой `relation[1]` — первичный
 * ключ связанного ресурса, а класс — `OneToOne`, становится парой «проверка + два изменения». Места ресурсов
 * (`WriteOperationNode` с ветвью `ManualUpdateResourceNode`) и их исполнители — из `src`. Парсер не менялся, поэтому
 * дерево операций (шаг 3) написано руками — так, как его должен будет вернуть парсер.
 *
 * Ограничения прототипа: только изменение и только ресурсы с `UpdateInterface`; ресурс места — над сущностями
 * (проверке нужен SQL его модели); связь по владению здесь не планируется (её планирует `WritePlanner` из `src`); у
 * цели, которая сама ссылается дальше, её проверка выполнится уже после изменения ресурса места; отказ проверки не
 * различает «аккаунта нет» и «аккаунт ссылается на другого сотрудника».
 */

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\ReferenceUpdate;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use LogicException;
use PDO;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\TargetElement;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\SqlBuilderWalker;

require __DIR__ . '/../vendor/autoload.php';

// =====================================================================================================================
// Use case'ы приложения: каждый меняет только своё и о связи аккаунта с сотрудником не знает
// =====================================================================================================================

/**
 * Изменение сотрудника. Возвращает, найден ли сотрудник.
 */
final readonly class UpdateEmployeeUseCase
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function update(int $id, ?string $first_name, ?string $last_name): bool
    {
        $sql = 'update employee set first_name = coalesce(:first_name, first_name), last_name = coalesce(:last_name, last_name)'
            . ' where id = :id';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'id' => $id,
            'first_name' => $first_name,
            'last_name' => $last_name,
        ]);
        error_log("UpdateEmployeeUseCase: {$sql} [id {$id}] → {$statement->rowCount()} row(s)");

        return $statement->rowCount() === 1;
    }
}

/**
 * Изменение аккаунта. Возвращает, найден ли аккаунт.
 */
final readonly class UpdateAccountUseCase
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function update(int $id, ?int $week_start): bool
    {
        $sql = 'update account set week_start = coalesce(:week_start, week_start) where id = :id';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'id' => $id,
            'week_start' => $week_start,
        ]);
        error_log("UpdateAccountUseCase: {$sql} [id {$id}] → {$statement->rowCount()} row(s)");

        return $statement->rowCount() === 1;
    }
}

// =====================================================================================================================
// Описание: три таблицы, два ресурса; оба ресурса изменяют себя сами (UpdateInterface)
// =====================================================================================================================

final class AccountEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT)]
    public const string WEEK_START = 'week_start';
}

/**
 * Таблица-посредник: учётные данные связывают аккаунт с сотрудником; своего первичного ключа у неё нет.
 * `account_id` — колонка соединения с `account` (в модель ресурса не входит), `employee_id` — колонка ссылки на
 * сотрудника.
 */
final class AccountCredentialEntity extends DatabaseEntitySource
{
    public const array TABLE = ['account_credential'];

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::INT, unique: true, mode: self::READ)]
    public const string EMPLOYEE_ID = 'employee_id';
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
}

#[ResourceAttribute('id', column: EmployeeEntity::ID)]
#[ResourceAttribute('first_name', column: EmployeeEntity::FIRST_NAME)]
#[ResourceAttribute('last_name', column: EmployeeEntity::LAST_NAME)]
final class EmployeeResource extends AbstractResource implements UpdateInterface
{
    public function __construct(
        private readonly UpdateEmployeeUseCase $update_employee,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'employee';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    public static function getModel(): string
    {
        return EmployeeEntity::class;
    }

    /**
     * Про аккаунт метод ничего не знает: `$link` пуст, что это сотрудник аккаунта из адреса — проверено до вызова.
     */
    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $is_found = $this->update_employee->update(
            id: $operation->identity->id,
            first_name: $operation->attributes->has('first_name') ? $operation->attributes->getString('first_name') : null,
            last_name: $operation->attributes->has('last_name') ? $operation->attributes->getString('last_name') : null,
        );

        return $is_found ? [EmployeeEntity::ID => $operation->identity->id] : [];
    }
}

/**
 * Аккаунт над `account LEFT JOIN account_credential`. Связь `employee` — 1:1, но её ключ лежит не в первичном ключе
 * аккаунта, а в колонке таблицы-посредника: `[account_credential.employee_id, employee.id]`. Модель — единственное
 * место, где названа таблица-посредник: по ней её находят и чтение, и проверка связи при записи.
 */
#[ResourceAttribute('id', column: AccountEntity::ID)]
#[ResourceAttribute('week_start', column: AccountEntity::WEEK_START)]
final class AccountResource extends AbstractResource implements UpdateInterface
{
    public function __construct(
        private readonly UpdateAccountUseCase $update_account,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'employee' => new OneToOne(
                resource: EmployeeResource::class,
                relation: [AccountCredentialEntity::EMPLOYEE_ID, EmployeeEntity::ID],
            ),
        ];
    }

    public static function getModel(): Join
    {
        return new LeftJoin(
            left: AccountEntity::class,
            right: AccountCredentialEntity::class,
            relation: [AccountEntity::ID, AccountCredentialEntity::ACCOUNT_ID],
        );
    }

    /**
     * Про сотрудника метод ничего не знает и колонку ссылки не возвращает: связь проверена до вызова.
     */
    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $is_found = $this->update_account->update(
            id: $operation->identity->id,
            week_start: $operation->attributes->has('week_start') ? $operation->attributes->getInt('week_start') : null,
        );

        return $is_found ? [AccountEntity::ID => $operation->identity->id] : [];
    }
}

// =====================================================================================================================
// Новое: два узла плана под эту операцию, их исполнители и планировщик
// =====================================================================================================================

/**
 * Проверка связи в плане записи: ресурс `resource` (аккаунт) с id из операции обязан ссылаться колонкой
 * `relation[0]` на цель (сотрудника) с id из той же операции — из её связи `name`. Стоит НАД изменениями
 * (`UpdateReferenceJoinNode`): пока проверка не прошла, ни один ресурс не изменён. Только форма, значений нет.
 */
final readonly class EntityThrowIfNotRelatedNode
{
    /**
     * @param class-string<AbstractResource> $resource ресурс места — тот, у кого колонка ссылки
     * @param class-string<AbstractResource> $target   цель ссылки
     * @param string                         $name     имя связи у ресурса места (`employee`)
     * @param array{0: string, 1: string}    $relation [колонка ссылки у ресурса места, первичный ключ цели]
     */
    public function __construct(
        public string $resource,
        public string $target,
        public string $name,
        public array $relation,
        public UpdateReferenceJoinNode $input,
    ) {}
}

/**
 * Изменение ресурса места и цели его ссылки в плане записи: сначала `owner` (ресурс места), затем `target` (цель).
 * Привязки между ними нет: стороны не передают друг другу ключей, связь проверил узел над ними. Только форма.
 */
final readonly class UpdateReferenceJoinNode
{
    /**
     * @param string $name имя связи у ресурса места (`employee`)
     */
    public function __construct(
        public string $name,
        public EntityThrowIfNotRelatedNode|WriteOperationNode $owner,
        public EntityThrowIfNotRelatedNode|WriteOperationNode $target,
    ) {}
}

/**
 * Исполнитель `EntityThrowIfNotRelatedNode`: один `SELECT` по модели ресурса места — есть ли строка с id из
 * операции, у которой колонка ссылки равна id цели из той же операции.
 *
 * Поток: операция ресурса места с операцией цели в связи `name` → `SELECT <pk> FROM <модель ресурса места> WHERE
 * <pk> = :id AND <relation[0]> = :key` → строка есть — операция идёт в `input` как есть; строки нет —
 * `WriteNotFoundException` (404) с именем цели, `input` не вызывается. Связи у операции нет — проверять нечего,
 * операция идёт дальше.
 *
 * `FROM` и колонки строит `ModelTree` ресурса места, поэтому колонка ссылки может лежать в присоединённой таблице
 * (`account LEFT JOIN account_credential`), и условие сущностей (`getCondition()`) применяется само. Только для
 * ресурса над сущностями: у чужого источника SQL нет. Отказ не различает «ресурса места нет» и «он ссылается на
 * другую цель» — в обоих случаях названа цель.
 */
final readonly class EntityThrowIfNotRelatedWriter implements PushExecutorInterface
{
    /**
     * @param class-string<AbstractResource> $resource
     * @param class-string<AbstractResource> $target
     * @param array{0: string, 1: string}    $relation
     */
    public function __construct(
        private PDO $pdo,
        private string $resource,
        private string $target,
        private string $name,
        private array $relation,
        private PushExecutorInterface $input,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $relationship = $operation->getRelationship(name: $this->name);
        if ($relationship === null) {
            return $this->input->push($operation, $link);
        }
        $child = $relationship->children[0];
        if (!$operation instanceof UpdateOperation || !$child instanceof UpdateOperation) {
            throw new LogicException("{$this->resource}::{$this->name}: the relationship check needs two UpdateOperation");
        }

        // Оба id — из запроса: аккаунт из адреса, сотрудник из документа. В базе ещё ничего не изменено
        $id = $operation->identity->id;
        $target_id = $child->identity->id;

        // SELECT по модели ресурса места: его строка с этим id, которая ссылается на эту цель
        $tree = ModelTree::of($this->resource);
        $primary = $this->resource::getPrimaryKeyColumnName();
        $column = $this->relation[0];
        $select = new Select(new TargetList([new TargetElement($tree->getExpression($primary, 't0'))]));
        $select->from[] = $tree->getFrom('t0', [
            $primary => true,
            $column => true,
        ]);
        $select->where->and(new OperatorExpression(
            '=',
            $tree->getExpression($primary, 't0'),
            new NamedParameter('id'),
        ));
        $select->where->and(new OperatorExpression(
            '=',
            $tree->getExpression($column, 't0'),
            new NamedParameter('key'),
        ));
        // Подготовленный запрос напрямую через PDO: выбирается первичный ключ, он не бывает NULL, поэтому `false`
        // от fetchColumn() — это только «строки нет»
        $sql = (string) preg_replace('/\s+/', ' ', $select->dispatch(new SqlBuilderWalker()));
        $statement = $this->pdo->prepare($sql);
        $statement->bindValue(':id', $id, PDO::PARAM_INT);
        $statement->bindValue(':key', $target_id, PDO::PARAM_INT);
        $statement->execute();
        $found = $statement->fetchColumn();
        error_log("{$sql}\n    → " . json_encode($found));
        if ($found === false) {
            $type = $this->target::getType();

            throw new WriteNotFoundException(
                type: $type,
                id: $target_id,
                detail: "{$type} {$target_id} is not related to {$this->resource::getType()} {$id}",
            );
        }

        return $this->input->push($operation, $link);
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => self::class,
            'resource' => $this->resource,
            'target' => $this->target,
            'name' => $this->name,
            'relation' => $this->relation,
            'input' => $this->input->explain(),
        ];
    }
}

/**
 * Исполнитель `UpdateReferenceJoinNode`: операция ресурса места → `owner`, операция цели из связи `name` → `target`.
 * Сам в базу не пишет.
 *
 * Поток: операция ресурса места с операцией цели в связи `name` → `owner` → `target` (без привязки, `$link` пуст) →
 * ключи ресурса места наверх. Связи у операции нет — пишется только ресурс места.
 */
final readonly class UpdateReferenceJoinWriter implements PushExecutorInterface
{
    public function __construct(
        private string $name,
        private PushExecutorInterface $owner,
        private PushExecutorInterface $target,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        // 1. Ресурс места: привязка — только та, что пришла ему самому (от маршрута или родителя)
        $keys = $this->owner->push($operation, $link);

        // 2. Цель ссылки: ключей ресурса места ей не нужно — что она его цель, уже проверено
        $relationship = $operation->getRelationship(name: $this->name);
        if ($relationship !== null) {
            $this->target->push($relationship->children[0], []);
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => self::class,
            'name' => $this->name,
            'owner' => $this->owner->explain(),
            'target' => $this->target->explain(),
        ];
    }
}

/**
 * Планировщик прототипа: дерево операций изменения → узлы плана. Заменяет здесь
 * `Plan\Write\WritePlanner::getPlace()` и умеет только то, что нужно прототипу: изменение (`UpdateOperation`)
 * ресурсов, которые изменяют себя сами (`UpdateInterface`), и связи-ссылки `OneToOne`.
 */
final class ReferenceUpdatePlanner
{
    /**
     * @param class-string<AbstractResource> $resource   ресурс места
     * @param list<WriteOperation>           $operations операции этого места
     */
    public function plan(string $resource, array $operations): EntityThrowIfNotRelatedNode|WriteOperationNode
    {
        if (array_any($operations, static fn(WriteOperation $operation): bool => !$operation instanceof UpdateOperation)) {
            throw new LogicException("{$resource}: the prototype plans updates only");
        }
        if (!is_a($resource, UpdateInterface::class, true)) {
            throw new LogicException("{$resource}: the prototype plans only resources with their own update()");
        }

        // Место ресурса: одна ветвь update, и это лист — ресурс изменяет себя сам (use case)
        $node = new WriteOperationNode(
            resource: $resource,
            add: null,
            update: new ManualUpdateResourceNode(
                resource: $resource,
            ),
            keep: null,
            remove: null,
        );

        // Связи ресурса в порядке объявления; в плане остаются только те, что есть в операциях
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

            // Связь-ссылка: ключ связи — первичный ключ связанного ресурса, а у ресурса места — колонка, которая на
            // него ссылается ([account_credential.employee_id, employee.id]). Только 1:1: на цель «многие к одному»
            // (справочник) ссылаются многие, изменять её через одного из них нельзя
            if ($relation[1] !== $relationship->resource::getPrimaryKeyColumnName() || !$relationship instanceof OneToOne) {
                throw new LogicException("{$resource}::{$name}: the prototype plans only OneToOne references");
            }
            if (ModelTree::of($resource)->isForeignData()) {
                throw new LogicException("{$resource}::{$name}: the relationship check needs a model of entities");
            }

            // Два узла под эту операцию: сверху проверка связи, под ней — два изменения подряд
            $node = new EntityThrowIfNotRelatedNode(
                resource: $resource,
                target: $relationship->resource,
                name: $name,
                relation: $relation,
                input: new UpdateReferenceJoinNode(
                    name: $name,
                    owner: $node,
                    // Узлы связанного ресурса — тем же правилом, на любую глубину
                    target: $this->plan(resource: $relationship->resource, operations: $children),
                ),
            );
        }

        return $node;
    }
}

/**
 * Дерево исполнителей по плану: два новых узла — здесь, места ресурсов — сборщиком `src`.
 */
function build(EntityThrowIfNotRelatedNode|WriteOperationNode $plan, WriterBuilder $builder, PDO $pdo): PushExecutorInterface
{
    if ($plan instanceof WriteOperationNode) {
        return $builder->build(plan: $plan);
    }

    return new EntityThrowIfNotRelatedWriter(
        pdo: $pdo,
        resource: $plan->resource,
        target: $plan->target,
        name: $plan->name,
        relation: $plan->relation,
        input: new UpdateReferenceJoinWriter(
            name: $plan->input->name,
            owner: build(plan: $plan->input->owner, builder: $builder, pdo: $pdo),
            target: build(plan: $plan->input->target, builder: $builder, pdo: $pdo),
        ),
    );
}

/**
 * План деревом строк: сверху вниз — порядок выполнения.
 */
function getPlanTree(EntityThrowIfNotRelatedNode|WriteOperationNode $plan, string $indent = ''): string
{
    if ($plan instanceof WriteOperationNode) {
        return "{$indent}WriteOperationNode {$plan->resource::getType()}: update = ManualUpdateResourceNode\n";
    }

    return "{$indent}EntityThrowIfNotRelatedNode {$plan->resource::getType()}.{$plan->relation[0]}"
        . " = {$plan->target::getType()}.{$plan->relation[1]}\n"
        . "{$indent}  UpdateReferenceJoinNode {$plan->input->name}\n"
        . "{$indent}    1. owner:\n" . getPlanTree(plan: $plan->input->owner, indent: "{$indent}       ")
        . "{$indent}    2. target:\n" . getPlanTree(plan: $plan->input->target, indent: "{$indent}       ");
}

/**
 * Строки трёх таблиц одной строкой на аккаунт — чтобы видеть, что изменилось.
 *
 * @return list<array<string, mixed>>
 */
function getRows(PDO $pdo): array
{
    return $pdo->query(
        'select a.id as account, a.week_start, c.employee_id as employee, e.first_name, e.last_name
           from account a join account_credential c on c.account_id = a.id join employee e on e.id = c.employee_id
          order by a.id',
    )->fetchAll(PDO::FETCH_ASSOC);
}

// =====================================================================================================================
// Шаг 0. База: аккаунт 101 → сотрудник 1, аккаунт 102 → сотрудник 2
// =====================================================================================================================

$pdo = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('create table account (id integer primary key, week_start integer not null)');
$pdo->exec('create table employee (id integer primary key, first_name text not null, last_name text not null)');
$pdo->exec('create table account_credential (account_id integer not null unique, employee_id integer not null unique)');
$pdo->exec('insert into account (id, week_start) values (101, 1), (102, 1)');
$pdo->exec("insert into employee (id, first_name, last_name) values (1, 'Anna', 'Old'), (2, 'Boris', 'Other')");
$pdo->exec('insert into account_credential (account_id, employee_id) values (101, 1), (102, 2)');

AccountResource::validate();
EmployeeResource::validate();

// =====================================================================================================================
// Шаг 1. Документ клиента: PATCH /accounts/101 — аккаунт в data, его сотрудник в included
// =====================================================================================================================

$document = [
    'data' => [
        'type' => 'account',
        'id' => '101',
        'attributes' => ['week_start' => 3],
        'relationships' => ['employee' => ['data' => ['type' => 'employee', 'id' => '1']]],
    ],
    'included' => [
        ['type' => 'employee', 'id' => '1', 'attributes' => ['first_name' => 'Patched', 'last_name' => 'Name']],
    ],
];
$route = RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountResource::class, id: '101')]);

echo "== 1. document\n", json_encode($document), "\n\n";

// =====================================================================================================================
// Шаг 2. Сегодняшний парсер документ отклоняет: связь по ссылке принимает только {type, id}, а ресурс из included
// остаётся «никем не использованным»
// =====================================================================================================================

echo "== 2. today's parser\n";
try {
    new UpdateDocumentParser()->parse(document: $document, route: $route);
    echo "accepted\n\n";
} catch (InvalidDocumentException $exception) {
    echo json_encode($exception->toError()), "\n\n";
}

// =====================================================================================================================
// Шаг 3. Дерево операций — то, что парсер должен вернуть по новому правилу: ссылка класса OneToOne с ресурсом в
// included — не ссылка (`references`), а изменение цели (`relationships`), как у связи по владению
// =====================================================================================================================

$statement = new UpdateOperation(
    resource: AccountResource::class,
    identity: new PersistentIdentity(
        id: 101,
    ),
    attributes: new AttributeValues(
        values: ['week_start' => 3],
    ),
    // Сама ссылка не записывается: в references её нет, employee_id документ не меняет
    references: new ReferenceValues(),
    relationships: [
        'employee' => new RelationshipOperation(
            replace: false,
            children: [
                new UpdateOperation(
                    resource: EmployeeResource::class,
                    identity: new PersistentIdentity(
                        id: 1,
                    ),
                    attributes: new AttributeValues(
                        values: ['first_name' => 'Patched', 'last_name' => 'Name'],
                    ),
                    references: new ReferenceValues(),
                    relationships: [],
                ),
            ],
        ),
    ],
);

// =====================================================================================================================
// Шаг 4. План: планировщик идёт по дереву операций от аккаунта, видит связь-ссылку `employee` и ставит над местом
// аккаунта два узла — проверку связи и под ней два изменения
// =====================================================================================================================

$plan = new ReferenceUpdatePlanner()->plan(resource: AccountResource::class, operations: [$statement]);

echo "== 4. plan\n", getPlanTree(plan: $plan), "\n";

// =====================================================================================================================
// Шаг 5. Дерево исполнителей по плану. Ресурсы — объекты из контейнера со своими use case'ами: места ресурсов строит
// WriterBuilder из src (WriteOperationWriter → ManualUpdateResourceWriter), два новых узла — функция build() выше
// =====================================================================================================================

$builder = new WriterBuilder(
    pdo: $pdo,
    lock: false,
    container: new ArrayContainer(
        services: [
            new AccountResource(
                update_account: new UpdateAccountUseCase(
                    pdo: $pdo,
                ),
            ),
            new EmployeeResource(
                update_employee: new UpdateEmployeeUseCase(
                    pdo: $pdo,
                ),
            ),
        ],
    ),
);
$tree = build(plan: $plan, builder: $builder, pdo: $pdo);

echo "== 5. execution tree\n", json_encode($tree->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n\n";

// =====================================================================================================================
// Шаг 6. Выполнение в транзакции. В stderr по порядку: SELECT проверки связи, use case аккаунта, use case сотрудника
// =====================================================================================================================

echo "== 6. PATCH /accounts/101 with employee 1\n";
echo 'before: ', json_encode(getRows(pdo: $pdo)), "\n";
$pdo->beginTransaction();
$keys = new WriteRootWriter(
    root: $tree,
    statements: [$statement],
    route: null,
)->execute();
$pdo->commit();
echo 'keys:   ', json_encode($keys), "\n";
echo 'after:  ', json_encode(getRows(pdo: $pdo)), "\n\n";

// =====================================================================================================================
// Шаг 7. Проверка принадлежности тем же планом и тем же деревом: адрес тот же, но в документе назван ЧУЖОЙ сотрудник 2
// (он — сотрудник аккаунта 102). Проверка не находит аккаунт 101 со ссылкой на сотрудника 2: ошибка 404, ни один use
// case не вызывается — в stderr только SELECT. Откатывать нечего, строки после совпадают со строками до
// =====================================================================================================================

$foreign_statement = new UpdateOperation(
    resource: AccountResource::class,
    identity: new PersistentIdentity(
        id: 101,
    ),
    attributes: new AttributeValues(
        values: ['week_start' => 5],
    ),
    references: new ReferenceValues(),
    relationships: [
        'employee' => new RelationshipOperation(
            replace: false,
            children: [
                new UpdateOperation(
                    resource: EmployeeResource::class,
                    identity: new PersistentIdentity(
                        id: 2,
                    ),
                    attributes: new AttributeValues(
                        values: ['first_name' => 'Hacked'],
                    ),
                    references: new ReferenceValues(),
                    relationships: [],
                ),
            ],
        ),
    ],
);

echo "== 7. PATCH /accounts/101 with employee 2 of another account\n";
echo 'before: ', json_encode(getRows(pdo: $pdo)), "\n";
$pdo->beginTransaction();
try {
    new WriteRootWriter(
        root: $tree,
        statements: [$foreign_statement],
        route: null,
    )->execute();
    $pdo->commit();
    echo "accepted\n";
} catch (WriteNotFoundException $exception) {
    $pdo->rollBack();
    echo 'error:  ', json_encode($exception->toError()), "\n";
}
echo 'after:  ', json_encode(getRows(pdo: $pdo)), "\n";
