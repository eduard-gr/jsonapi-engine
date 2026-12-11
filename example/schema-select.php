<?php

/**
 * Чтение по схеме адреса (`Schema\Schema`) на базе примера `example/db`: семь запросов через
 * параметры запроса → сверку `include` со схемой → `QueryParser` → `SelectPlanner` → документ.
 *
 *     php example/schema-select.php
 *
 * Схема при чтении делает две вещи:
 *  1. АДРЕС: узлы с `id` от корня вниз — цепочка предков по связям владения. Запрошенный узел — тот узел адреса, чей
 *     ресурс запрошен (`Schema::getNode()`): у него есть `id` — запрошен один ресурс (`GET /certificates/1`,
 *     `GET /certificates/1/domains/2`), в ответе объект; нет — коллекция (`GET /certificates`,
 *     `GET /certificates/1/domains`), в ответе список.
 *     Одна и та же схема «сертификат 1 → domains → logs» — это и `GET /certificates/1?include=domains.logs`
 *     (запрос 1, запрошен сертификат), и `GET /certificates/1/domains?include=logs` (запрос 3, запрошен домен).
 *     Схему получает планировщик: условие по `id`, предки как CTE, 404 вместо пустого ответа.
 *  2. РАЗРЕШЁННЫЕ `include` (`Parser\QuerySchemaChecker`): пути от запрошенного узла вниз. Путь, которого в схеме
 *     нет, на этом адресе не существует, хотя ресурс связь и объявляет, — 400 (запрос 2: `provider`). Шаг отдельный,
 *     до `QueryParser`: парсер берёт связи из ресурса и о схеме не знает.
 *
 * Глубже схемы чтение не уходит: `include` и фильтр наличия связи — только по её узлам, а связь-ссылка, которой в
 * схеме нет (`certificate.provider`), из ответа убирается — в `relationships` сертификата ниже её нет. Атрибуты,
 * обычные фильтры и сортировку схема не ограничивает.
 */

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\SchemaSelect;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\QuerySchemaChecker;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Schema\Schema;
use Ggs\JsonApiEngine\Schema\SchemaLink;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db/connection.php';

/**
 * Предки адреса строкой, от дальнего к ближнему.
 *
 * @param list<SchemaLink> $links предки от ближайшего, как их отдаёт `Schema::getLinks()`
 */
function getAncestorLine(array $links): string
{
    return $links === [] ? '—' : implode(' → ', array_map(
        static fn(SchemaLink $link): string => "{$link->resource::getType()} {$link->id} ({$link->name})",
        array_reverse($links),
    ));
}

// =====================================================================================================================
// Приложение: схемы адресов. Ресурсы — из example/Resource; у сертификата объявлены provider, detail, delivery,
// domains, но адреса ниже разрешают только domains и logs
// =====================================================================================================================

/**
 * Домен с журналом — поддерево, общее для всех адресов ниже.
 */
function getDomainSchema(?int $domain_id = null): Schema
{
    return new Schema(
        resource: DomainResource::class,
        relationships: [
            'logs' => new Schema(
                resource: LogResource::class,
            ),
        ],
        id: $domain_id,
    );
}

/**
 * `GET /certificates` — коллекция без предков: корень без `id`.
 */
function getCertificatesSchema(): Schema
{
    return new Schema(
        resource: CertificateResource::class,
        relationships: [
            'domains' => getDomainSchema(),
        ],
    );
}

/**
 * Сертификат из адреса и его домены. Как ресурс — `GET /certificates/{id}` с разрешённым `include=domains.logs`;
 * как коллекция — `GET /certificates/{id}/domains` с разрешённым `include=logs`.
 */
function getCertificateSchema(int $certificate_id): Schema
{
    return new Schema(
        resource: CertificateResource::class,
        relationships: [
            'domains' => getDomainSchema(),
        ],
        id: $certificate_id,
    );
}

/**
 * `GET /certificates/{id}/domains/{id}` — два шага адреса: сертификат — предок, домен — запрошенный ресурс.
 */
function getCertificateDomainSchema(int $certificate_id, int $domain_id): Schema
{
    return new Schema(
        resource: CertificateResource::class,
        relationships: [
            'domains' => getDomainSchema(domain_id: $domain_id),
        ],
        id: $certificate_id,
    );
}

// =====================================================================================================================
// Запросы. Контроллер: схема → параметры запроса → сверка include со схемой → QueryParser → план → документ
// =====================================================================================================================

$builder = new ReaderBuilder(
    pdo: getPDO(),
    container: new ArrayContainer(
        services: ExampleResources::getAll(pdo: getPDO()),
    ),
);

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 1. Ресурс: последний узел с id — сертификат 1; domains и logs под ним — разрешённые include
// ---------------------------------------------------------------------------------------------------------------------

echo "== 1. GET /certificates/1?include=domains.logs\n";
try {
    $schema = getCertificateSchema(certificate_id: Schema::getCanonicalId(resource: CertificateResource::class, id: '1'));
        $query_request = new QueryRequest(
        include: 'domains.logs',
        fields: ['certificate' => 'code', 'domain' => 'domain_name', 'log' => 'log_level'],
    );
    // Запрошенный узел — узел адреса с запрошенным ресурсом
    $node = $schema->getNode(resource: CertificateResource::class);
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
    echo 'requested: ', $node->resource::getType(), ' ', $node->id, ', ancestors: ', getAncestorLine(links: $schema->getLinks(node: $node)), "\n";
    echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 2. Тот же адрес, include=provider: ресурс сертификата эту связь объявляет, схема адреса — нет. 400 до парсера
// ---------------------------------------------------------------------------------------------------------------------

echo "== 2. GET /certificates/1?include=provider\n";
try {
    $schema = getCertificateSchema(certificate_id: Schema::getCanonicalId(resource: CertificateResource::class, id: '1'));
        $query_request = new QueryRequest(
        include: 'provider',
    );
    // Запрошенный узел — узел адреса с запрошенным ресурсом
    $node = $schema->getNode(resource: CertificateResource::class);
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
    echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 3. ТА ЖЕ схема, что в запросе 1, но адрес — коллекция: первый узел без id — домены; сертификат 1 — предок
// ---------------------------------------------------------------------------------------------------------------------

echo "== 3. GET /certificates/1/domains?include=logs\n";
try {
    $schema = getCertificateSchema(certificate_id: Schema::getCanonicalId(resource: CertificateResource::class, id: '1'));
        $query_request = new QueryRequest(
        include: 'logs',
        fields: ['domain' => 'domain_name', 'log' => 'log_level'],
    );
    // Запрошенный узел — узел адреса с запрошенным ресурсом
    $node = $schema->getNode(resource: DomainResource::class);
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
    echo 'requested: ', $node->resource::getType(), ' list, ancestors: ', getAncestorLine(links: $schema->getLinks(node: $node)), "\n";
    echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 4. Ресурс под предком: два узла с id, запрошен последний — домен 2 сертификата 1
// ---------------------------------------------------------------------------------------------------------------------

echo "== 4. GET /certificates/1/domains/2?include=logs\n";
try {
    $schema = getCertificateDomainSchema(
        certificate_id: Schema::getCanonicalId(resource: CertificateResource::class, id: '1'),
        domain_id: Schema::getCanonicalId(resource: DomainResource::class, id: '2'),
    );
        $query_request = new QueryRequest(
        include: 'logs',
        fields: ['domain' => 'domain_name', 'log' => 'log_level'],
    );
    // Запрошенный узел — узел адреса с запрошенным ресурсом
    $node = $schema->getNode(resource: DomainResource::class);
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
    echo 'requested: ', $node->resource::getType(), ' ', $node->id, ', ancestors: ', getAncestorLine(links: $schema->getLinks(node: $node)), "\n";
    echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 5. Домен 2 не принадлежит сертификату 2: предок из схемы стал условием запроса — 404
// ---------------------------------------------------------------------------------------------------------------------

echo "== 5. GET /certificates/2/domains/2\n";
try {
    $schema = getCertificateDomainSchema(
        certificate_id: Schema::getCanonicalId(resource: CertificateResource::class, id: '2'),
        domain_id: Schema::getCanonicalId(resource: DomainResource::class, id: '2'),
    );
        $query_request = new QueryRequest(
        fields: ['domain' => 'domain_name'],
    );
    // Запрошенный узел — узел адреса с запрошенным ресурсом
    $node = $schema->getNode(resource: DomainResource::class);
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
    echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 6. Коллекция без предков: корень без id. Фильтр — как раньше, схема его не касается
// ---------------------------------------------------------------------------------------------------------------------

echo "== 6. GET /certificates?include=domains&filter[status]=ACTIVE&filter[created_at][lt]=2026-01-15\n";
try {
    $schema = getCertificatesSchema();
        $query_request = new QueryRequest(
        include: 'domains',
        fields: ['certificate' => 'code', 'domain' => 'domain_name'],
        filter: ['status' => 'ACTIVE', 'created_at' => ['lt' => '2026-01-15']],
    );
    // Запрошенный узел — узел адреса с запрошенным ресурсом
    $node = $schema->getNode(resource: CertificateResource::class);
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
    echo 'requested: ', $node->resource::getType(), ' list, ancestors: ', getAncestorLine(links: $schema->getLinks(node: $node)), "\n";
    echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n\n";
}

// ---------------------------------------------------------------------------------------------------------------------
// Запрос 7. Неканонический идентификатор в адресе — 404, до схемы дело не доходит
// ---------------------------------------------------------------------------------------------------------------------

echo "== 7. GET /certificates/01\n";
try {
    $schema = getCertificateSchema(certificate_id: Schema::getCanonicalId(resource: CertificateResource::class, id: '01'));
    echo "accepted\n";
} catch (JsonApiExceptionInterface $exception) {
    echo 'error: ', json_encode($exception->toError()), "\n";
}
