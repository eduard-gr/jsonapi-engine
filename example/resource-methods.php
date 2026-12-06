<?php

declare(strict_types=1);

/**
 * Ресурс сам решает, как писать свою модель, — методы `insert()`, `update()`, `delete()` вместо записи движка. Три
 * запроса по вложенному маршруту через весь конвейер записи: `POST /certificates/1/domains`,
 * `PATCH /certificates/1/domains/2`, `DELETE /certificates/1/domains/3`. Интерфейсы, узлы плана и исполнители — в
 * `src` (`Resource\InsertInterface`/`UpdateInterface`/`DeleteInterface`, `Plan\…\Manual…ResourceNode`,
 * `Executor\…\Manual…ResourceWriter`), в файле — UseCase, ресурсы и пример.
 *
 * Зачем: у записи обычно есть свой бизнес-процесс (UseCase). Ресурс объявляет интерфейс операции (признак, как
 * `SerializeInterface` у чтения) — и движок для него строку не строит и SQL не выполняет: он передаёт операцию в
 * метод ресурса, а тот вызывает UseCase приложения, который делает всё сам, включая запись в базу. Обратно движку
 * нужны только ключи строки; пустые ключи у изменения и удаления — «не найдено» (404).
 *
 * Каждый запрос идёт по одному и тому же пути — `WriteDocumentParser` → `WritePlanner` → `WriterBuilder::getRoot()` —
 * для двух ресурсов с одинаковым описанием; разница только в интерфейсах, и её видит планировщик:
 *
 *     1. DomainResource implements                    2. DirectDomainResource — без своей логики
 *        InsertInterface, UpdateInterface,
 *        DeleteInterface
 *     WriteOperationNode                              WriteOperationNode
 *       ├ add:    ManualInsertResourceNode              ├ add:    InsertResourceNode └ InsertEntityNode
 *       ├ update: ManualUpdateResourceNode              ├ update: UpdateResourceNode └ UpdateEntityNode
 *       └ remove: ManualDeleteResourceNode              └ remove: DeleteEntityNode
 *          (листья: метод ресурса)                         (строка из операции → SQL движка)
 *
 * В плане запроса есть только ветвь его операции. Слева под узлом ресурса ничего нет: таблицы, колонки и SQL — дело
 * UseCase. Метод получает операцию в терминах ресурса (атрибуты по именам API) и колонки связи с родителем. Сборщик
 * отображает узлы в одноимённых исполнителей (`…Writer`); объект ресурса с его зависимостями (UseCase) даёт
 * контейнер.
 *
 * Что берёт на себя ресурс, когда пишет сам (движок этого больше не делает и не проверяет):
 *  - все таблицы модели и условие сущности (`getCondition()`);
 *  - привязку к родителю: при вставке значение из `$link` надо записать самому, при изменении и удалении — искать
 *    строку по id И колонкам `$link` (чужая строка — «не найдено»);
 *  - ключи в ответе: первичный ключ и колонки, по которым привязываются дети ресурса.
 * Чужой источник (`ForeignDataSource`) тоже пишет сам, но на уровне модели и получает строку в колонках; здесь —
 * уровень ресурса и операция JSON:API.
 *
 * Родитель — в маршруте: план получает `EntityRouteParentNode`, id — значение у сборщика (как в
 * example/insert-route.php); он один раз проверяет, что сертификат есть, и даёт корню колонку связи
 * `certificate_id`.
 *
 * Запуск: php example/resource-methods.php   # вызовы UseCase и SQL — в stderr; транзакции откатываются
 */

namespace Ggs\JsonApiEngine\Example\ResourceMethods;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use InvalidArgumentException;
use PDO;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db/connection.php';

// ============================================================================================================
// Клиентский код примера: UseCase и ресурсы
// ============================================================================================================

/**
 * Сторонний код приложения — UseCase «добавить домен к сертификату». О движке, ресурсах и JSON:API ничего не знает:
 * обычные аргументы, свой SQL. Делает всё сам: проверяет правило, пишет домен, запускает проверку домена (в примере —
 * строка в `domain_logs`). Работает в транзакции вызывающего: то же подключение.
 */
final readonly class AddDomainUseCase
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @return int id созданного домена
     * @throws InvalidArgumentException имя домена не принимается
     */
    public function execute(int $certificate_id, string $domain_name, bool $is_primary): int
    {
        error_log("AddDomainUseCase::execute(certificate_id: {$certificate_id}, domain_name: {$domain_name})");

        if (str_starts_with($domain_name, '*.')) {
            throw new InvalidArgumentException('wildcard domains are not allowed');
        }

        $this->pdo
            ->prepare('insert into domains (certificate_id, domain_name, is_primary) values (:certificate_id, :domain_name, :is_primary)')
            ->execute(['certificate_id' => $certificate_id, 'domain_name' => $domain_name, 'is_primary' => (int) $is_primary]);
        $domain_id = (int) $this->pdo->lastInsertId();
        error_log("    insert into domains … → {$domain_id}");

        $this->pdo
            ->prepare("insert into domain_logs (domain_id, log_level, message) values (:id, 'INFO', :message)")
            ->execute(['id' => $domain_id, 'message' => "validation started for {$domain_name}"]);
        error_log('    insert into domain_logs …');

        return $domain_id;
    }
}

/**
 * UseCase «переименовать домен сертификата». Ищет домен по id и сертификату — чужой домен «не найден». Имя не
 * прислано (`null`) — только проверяет, что домен есть.
 */
final readonly class RenameDomainUseCase
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @return bool false — у сертификата нет такого домена
     * @throws InvalidArgumentException имя домена не принимается
     */
    public function execute(int $certificate_id, int $domain_id, ?string $domain_name): bool
    {
        error_log("RenameDomainUseCase::execute(certificate_id: {$certificate_id}, domain_id: {$domain_id})");

        if ($domain_name !== null && str_starts_with($domain_name, '*.')) {
            throw new InvalidArgumentException('wildcard domains are not allowed');
        }
        $found = $this->pdo->prepare('select 1 from domains where id = :id and certificate_id = :certificate_id');
        $found->execute(['id' => $domain_id, 'certificate_id' => $certificate_id]);
        if ($found->fetchColumn() === false) {
            return false;
        }
        if ($domain_name === null) {
            return true;
        }

        $this->pdo
            ->prepare('update domains set domain_name = :domain_name where id = :id')
            ->execute(['id' => $domain_id, 'domain_name' => $domain_name]);
        error_log('    update domains …');
        $this->pdo
            ->prepare("insert into domain_logs (domain_id, log_level, message) values (:id, 'INFO', :message)")
            ->execute(['id' => $domain_id, 'message' => "renamed to {$domain_name}, validation restarted"]);
        error_log('    insert into domain_logs …');

        return true;
    }
}

/**
 * UseCase «убрать домен у сертификата». Ищет домен по id и сертификату — чужой домен «не найден». Журнал домена
 * уходит вместе с ним (каскад базы).
 */
final readonly class RemoveDomainUseCase
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @return bool false — у сертификата нет такого домена
     */
    public function execute(int $certificate_id, int $domain_id): bool
    {
        error_log("RemoveDomainUseCase::execute(certificate_id: {$certificate_id}, domain_id: {$domain_id})");

        $delete = $this->pdo->prepare('delete from domains where id = :id and certificate_id = :certificate_id');
        $delete->execute(['id' => $domain_id, 'certificate_id' => $certificate_id]);
        error_log("    delete from domains … → {$delete->rowCount()}");

        return $delete->rowCount() > 0;
    }
}

/**
 * `certificate` примера: нужен только как родитель вложенного маршрута — по связи на каждый ресурс домена этого
 * файла: `domains` → `DomainResource`, `direct_domains` → `DirectDomainResource`.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
final class CertificateResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getRelationships(): array
    {
        return [
            'domains' => new OneToMany(
                resource: DomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
            'direct_domains' => new OneToMany(
                resource: DirectDomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}

/**
 * `domain` примера: таблица `domains`. Пишет себя сам во всех трёх операциях (`InsertInterface`, `UpdateInterface`,
 * `DeleteInterface`): методы `insert()`, `update()`, `delete()` — переводчики между операцией JSON:API и UseCase
 * приложения (зависимости из конструктора). Запись в базу делают UseCase, не движок.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('domain_name', column: DomainsEntity::DOMAIN_NAME)]
#[ResourceAttribute('is_primary', column: DomainsEntity::IS_PRIMARY)]
final class DomainResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'domain';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public function __construct(
        private readonly AddDomainUseCase $add_domain,
        private readonly RenameDomainUseCase $rename_domain,
        private readonly RemoveDomainUseCase $remove_domain,
    ) {}

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        try {
            // UseCase делает всё сам, включая INSERT; аргументы — из операции и связи с родителем
            $domain_id = $this->add_domain->execute(
                certificate_id: (int) $link[DomainsEntity::CERTIFICATE_ID],
                domain_name: $operation->attributes->has('domain_name') ? $operation->attributes->getString('domain_name') : '',
                is_primary: $operation->attributes->has('is_primary') && $operation->attributes->getBool('is_primary'),
            );
        } catch (InvalidArgumentException $exception) {
            // Отказ UseCase → ошибка атрибута для клиента (400)
            throw new InvalidAttributeException(
                attribute: 'domain_name',
                detail: $exception->getMessage(),
            );
        }

        // Движку нужны только ключи созданной строки
        return [DomainsEntity::ID => $domain_id];
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $domain_name = $operation->attributes->has('domain_name') ? $operation->attributes->getNullableString('domain_name') : null;
        try {
            // Принадлежность сертификату из $link проверяет UseCase: чужой домен он не найдёт
            $found = $this->rename_domain->execute(
                certificate_id: (int) $link[DomainsEntity::CERTIFICATE_ID],
                domain_id: $operation->identity->id,
                domain_name: $domain_name,
            );
        } catch (InvalidArgumentException $exception) {
            throw new InvalidAttributeException(
                attribute: 'domain_name',
                detail: $exception->getMessage(),
            );
        }

        // Пустые ключи — «не найдено»: движок ответит 404
        return $found ? [DomainsEntity::ID => $operation->identity->id] : [];
    }

    #[\Override]
    public function delete(DeleteOperation $operation, array $link): array
    {
        $found = $this->remove_domain->execute(
            certificate_id: (int) $link[DomainsEntity::CERTIFICATE_ID],
            domain_id: $operation->identity->id,
        );

        return $found ? [DomainsEntity::ID => $operation->identity->id] : [];
    }
}

/**
 * Тот же `domain` без своей логики: описание как у `DomainResource`, интерфейсов своей записи нет — вставку,
 * изменение и удаление выполняет движок (операция → строка → SQL по таблице `domains`). UseCase не вызываются.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('domain_name', column: DomainsEntity::DOMAIN_NAME)]
#[ResourceAttribute('is_primary', column: DomainsEntity::IS_PRIMARY)]
final class DirectDomainResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'domain';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }
}

/**
 * Имя класса узла ветви плана; сторож `WriteLinkedKeyNode` и отсутствие ветви в примере не встречаются.
 */
function getBranch(?object $node): ?string
{
    return $node === null ? null : $node::class;
}

/**
 * Запрос по вложенному маршруту `/certificates/{id}/domains…` для ресурса домена `$resource`: дерево операций →
 * план → дерево исполнения → выполнение в транзакции, которая откатывается. Печатает ветви места из плана, дерево
 * исполнения, ключи корня, строку домена после запроса и строки, которые появились в `domain_logs` (их пишут
 * только UseCase).
 *
 * @param class-string<AbstractResource> $resource     ресурс точки входа
 * @param list<WriteOperation>   $statements        корни дерева операций (из `WriteDocumentParser`)
 */
function run(PDO $pdo, WriterBuilder $builder, string $title, string $resource, array $statements): void
{
    echo "\n#### {$title}\n";
    error_log("#### {$title}");

    // Форма: какой узел нужен ветви, решает планировщик — по интерфейсам ресурса
    $plan = new WritePlanner()->plan(
        resource: $resource,
        statements: $statements,
        // Путь маршрута `/certificates/{id}/domains…`: связь сертификата с ресурсом находится по классам
        route: RoutePath::ofCollection(
            segments: [
                new RouteSegment(
                    resource: CertificateResource::class,
                    id: CERTIFICATE_ID,
                ),
                new RouteSegment(
                    resource: $resource,
                ),
            ],
        ),
    );
    printPlan(plan: $plan);
    // Значения операций — корни; id родителя из адреса уже в плане
    $writer = $builder->getRoot(plan: $plan, statements: $statements);
    echo json_encode($writer->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

    $last_log_id = (int) $pdo->query('select max(id) from domain_logs')->fetchColumn();

    $pdo->beginTransaction();
    try {
        $keys = $writer->execute();
        echo 'keys: ', json_encode($keys), "\n";

        $domain = $pdo->prepare('select id, certificate_id, domain_name from domains where id = :id');
        $domain->execute(['id' => $keys[0][DomainsEntity::ID]]);
        echo 'domain: ', json_encode($domain->fetch(PDO::FETCH_ASSOC)), "\n";

        $logs = $pdo->prepare('select domain_id, message from domain_logs where id > :id');
        $logs->execute(['id' => $last_log_id]);
        echo 'domain_logs: ', json_encode($logs->fetchAll(PDO::FETCH_ASSOC)), "\n";
    } finally {
        $pdo->rollBack();
    }
}

/**
 * Ветви места корня: класс узла плана на каждую операцию, которая есть в запросе.
 */
function printPlan(WriteRootNode $plan): void
{
    if (!$plan->input instanceof WriteOperationNode) {
        return;
    }
    $branches = array_filter([
        'add' => getBranch(node: $plan->input->add),
        'update' => getBranch(node: $plan->input->update),
        'remove' => getBranch(node: $plan->input->remove),
    ]);
    foreach ($branches as $branch => $node) {
        echo "plan, {$branch} branch: {$node}\n";
    }
}

/**
 * Один запрос для обоих ресурсов домена: сам пишет себя / пишет движок.
 *
 * @param list<WriteOperation> $own    корни для `DomainResource`
 * @param list<WriteOperation> $direct корни для `DirectDomainResource`
 */
function compare(PDO $pdo, WriterBuilder $builder, string $request, array $own, array $direct): void
{
    echo "\n######## {$request}\n";
    run(
        pdo: $pdo,
        builder: $builder,
        title: "1. {$request}: the resource writes itself, the use case does everything",
        resource: DomainResource::class,
        statements: $own,
    );
    run(
        pdo: $pdo,
        builder: $builder,
        title: "2. {$request}: without custom logic, the engine writes the table",
        resource: DirectDomainResource::class,
        statements: $direct,
    );
}

// ============================================================================================================
// Пример: вложенный маршрут /certificates/1/domains…
// ============================================================================================================

/** id родителя из маршрута `/certificates/{id}/domains…` */
const CERTIFICATE_ID = 1;

const POST_DOCUMENT = [
    'data' => [
        'type' => 'domain',
        'attributes' => ['domain_name' => 'new.green1.net'],
    ],
];

/** `PATCH /certificates/1/domains/2`: домен 2 принадлежит сертификату 1 */
const PATCH_DOCUMENT = [
    'data' => [
        'type' => 'domain',
        'id' => '2',
        'attributes' => ['domain_name' => 'renamed.green1.net'],
    ],
];

$pdo = getPDO();

// Контейнер зависимостей приложения: объекты ресурсов, DomainResource — со своими зависимостями (UseCase).
// lock — FOR KEY SHARE в проверке родителя: в PostgreSQL true; SQLite примера такой конструкции не знает
$builder = new WriterBuilder(
    pdo: $pdo,
    lock: false,
    container: new ArrayContainer(
        services: [
            new DomainResource(
                add_domain: new AddDomainUseCase(
                    pdo: $pdo,
                ),
                rename_domain: new RenameDomainUseCase(
                    pdo: $pdo,
                ),
                remove_domain: new RemoveDomainUseCase(
                    pdo: $pdo,
                ),
            ),
            new DirectDomainResource(),
        ],
    ),
);

echo json_encode(POST_DOCUMENT, JSON_UNESCAPED_SLASHES), "\n";
compare(
    pdo: $pdo,
    builder: $builder,
    request: 'POST /certificates/1/domains',
    own: new InsertDocumentParser()->parse(document: POST_DOCUMENT, route: RoutePath::ofCollection(segments: [new RouteSegment(resource: DomainResource::class)])),
    direct: new InsertDocumentParser()->parse(document: POST_DOCUMENT, route: RoutePath::ofCollection(segments: [new RouteSegment(resource: DirectDomainResource::class)])),
);

echo "\n", json_encode(PATCH_DOCUMENT, JSON_UNESCAPED_SLASHES), "\n";
compare(
    pdo: $pdo,
    builder: $builder,
    request: 'PATCH /certificates/1/domains/2',
    own: [new UpdateDocumentParser()->parse(document: PATCH_DOCUMENT, route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: DomainResource::class, id: '2')]))],
    direct: [new UpdateDocumentParser()->parse(document: PATCH_DOCUMENT, route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: DirectDomainResource::class, id: '2')]))],
);

compare(
    pdo: $pdo,
    builder: $builder,
    request: 'DELETE /certificates/1/domains/3',
    own: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: DomainResource::class, id: '3')]))],
    direct: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: DirectDomainResource::class, id: '3')]))],
);
