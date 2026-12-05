<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Controller;

use Ggs\JsonApiEngine\Document\Document;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use Ggs\JsonApiEngine\Plan\Select\JoinNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNode;
use LogicException;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Точка входа endpoint'а `GET /certificates`: корневой ресурс — `CertificateResource`.
 *
 * Поток: вход — параметры запроса JSON:API (`$_GET`) → выход — `Document` (get()) или план select после всех
 * шагов планировщика, где каждый владелец запроса — `EntityScanNode` с pg_builder `Select` (plan()).
 *
 * get() = plan() + `ReaderBuilder::getDocument()`: дерево читателей с новым реестром на каждый вызов. Запросы
 * выполняются, только когда документ сериализуют (`json_encode()`).
 *
 * Контейнер зависимостей (PSR-11) контроллер получает от приложения и передаёт сборщику: из него берутся объекты
 * клиентских классов.
 *
 * Что клиенту можно (include, fields, filter, sort), описывает сам ресурс: схемы endpoint'а пока нет.
 * Роутинг и HTTP — снаружи: вызывающий код выбирает контроллер по пути и превращает исключения
 * в ответ 400/404.
 */
final class CertificatesController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ContainerInterface $container,
        private readonly QueryParser $parser = new QueryParser(),
        private readonly SelectPlanner $planner = new SelectPlanner(),
    ) {}

    /**
     * Документ JSON:API по запросу.
     *
     * @param QueryRequest $query_request параметры запроса
     *
     * @throws InvalidQueryException     запрос клиента не прошёл проверку по ресурсу (400)
     * @throws ResourceNotFoundException ресурс не найден (404)
     */
    public function get(QueryRequest $query_request): Document
    {
        return (new ReaderBuilder(pdo: $this->pdo, container: $this->container))->getDocument(plan: $this->plan(query_request: $query_request));
    }

    /**
     * План select по запросу (для отладки: `example/certificates.php` печатает его).
     *
     * @param QueryRequest $query_request параметры запроса
     * @return EntityScanNode|JoinNode корень плана после шага sql: владелец запроса с собранным Select (EntityScanNode)
     *                              или соединение над такими владельцами
     *
     * @throws InvalidQueryException     запрос клиента не прошёл проверку по ресурсу (400)
     * @throws ResourceNotFoundException ресурс не найден (404)
     */
    public function plan(QueryRequest $query_request): EntityScanNode|JoinNode
    {
        $tree = $this->parser->parse(resource: CertificateResource::class, query_request: $query_request);
        $plan = $this->planner->plan(tree: $tree)['sql'];

        // После шага sql каждый владелец запроса — EntityScanNode; ResourceNode или EntityScanNodeDraft в корне — ошибка планировщика
        if (!$plan instanceof EntityScanNode && !$plan instanceof JoinNode) {
            throw new LogicException('Plan after the sql step must start with EntityScanNode or JoinNode, got ' . $plan::class);
        }

        return $plan;
    }
}
