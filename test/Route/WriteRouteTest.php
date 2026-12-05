<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\EntityRouteParentWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Write\EntityRouteParentNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Route\RouteLink;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\CalibrationResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\PointResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\SensorResource;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../example/db/connection.php';

/**
 * Маршрут при записи: тот же путь (`Route\RoutePath`), что у чтения, получает `WritePlanner::plan()` с `route`.
 * Путь из нескольких предков проверяется одним запросом до первой записи; id самого ресурса парсер берёт из того же
 * пути (`UpdateDocumentParser`, `DeleteDocumentParser`), поэтому id операции и id адреса разойтись не могут.
 *
 * Датчик 5 с калибровкой 50, датчик 6 без калибровок — SQLite в памяти; сертификат 1 с доменами 1–3 — база примера
 * (транзакция с откатом).
 */
final class WriteRouteTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table sensors (id integer primary key, name text not null)');
        $this->pdo->exec('create table calibrations (id integer primary key, sensor_id integer not null, value integer not null)');
        $this->pdo->exec('create table points (id integer primary key, calibration_id integer not null, level integer not null)');
        $this->pdo->exec("insert into sensors (id, name) values (5, 'tank'), (6, 'spare')");
        $this->pdo->exec('insert into calibrations (id, sensor_id, value) values (50, 5, 100)');
    }

    public function testPathBecomesLinksOfRouteParent(): void
    {
        $plan = self::getPointsPlan(sensor_id: 5, calibration_id: 50);

        // Предки от ближайшего: родитель корня, затем его предок — с id из адреса
        self::assertEquals(
            new EntityRouteParentNode(
                links: [
                    new RouteLink(
                        resource: CalibrationResource::class,
                        id: 50,
                        key: 'id',
                        column: 'calibration_id',
                    ),
                    new RouteLink(
                        resource: SensorResource::class,
                        id: 5,
                        key: 'id',
                        column: 'sensor_id',
                    ),
                ],
            ),
            $plan->route,
        );
    }

    public function testInsertUnderTwoAncestors(): void
    {
        // Исполнители пишут каждый запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        $writer = $this->getPointsWriter(sensor_id: 5, calibration_id: 50);

        $route = $writer->explain()['route'];
        self::assertSame(EntityRouteParentWriter::class, $route['node']);
        self::assertSame(50, $route['id']);
        self::assertSame([5], array_column($route['ancestors'], 'id'));

        self::assertSame([50], array_column($writer->execute(), 'calibration_id'));
        self::assertSame([['calibration_id' => 50, 'level' => 3]], $this->pdo->query('select calibration_id, level from points')->fetchAll());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function getBrokenChains(): iterable
    {
        // Калибровка 50 есть, но у датчика 5
        yield 'parent under another ancestor' => [6, 50];
        yield 'unknown ancestor' => [999, 50];
        yield 'unknown parent' => [5, 999];
    }

    #[DataProvider('getBrokenChains')]
    public function testBrokenChainIsNotFoundBeforeTheFirstWrite(int $sensor_id, int $calibration_id): void
    {
        $this->expectErrorLog();
        try {
            $this->getPointsWriter(sensor_id: $sensor_id, calibration_id: $calibration_id)->execute();
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            // Какое звено не сошлось, не выясняется: под этим путём нет родителя
            self::assertSame(['type' => 'calibration', 'id' => (string) $calibration_id], $exception->toError()['meta']);
        }
        self::assertSame([], $this->pdo->query('select id from points')->fetchAll());
    }

    public function testRouteMustLeadToTheEntryResource(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the entry point is ' . PointResource::class);
        new WritePlanner()->plan(
            resource: PointResource::class,
            statements: [],
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: CalibrationResource::class,
                    ),
                ],
            ),
        );
    }

    public function testOneRouteServesParserAndPlanner(): void
    {
        $this->expectErrorLog();
        $pdo = getPDO();
        $pdo->beginTransaction();
        try {
            $builder = new WriterBuilder(
                pdo: $pdo,
                lock: false,
                container: new ArrayContainer(
                    services: ExampleResources::getAll(),
                ),
            );

            // DELETE /certificates/2/domains/2: домен 2 принадлежит сертификату 1 — по этому адресу его нет
            $route = self::getDomainRoute(certificate_id: 2, domain_id: 2);
            $statements = [new DeleteDocumentParser()->parse(route: $route)];
            try {
                $builder->getRoot(plan: new WritePlanner()->plan(resource: DomainResource::class, statements: $statements, route: $route), statements: $statements)->execute();
                self::fail('WriteNotFoundException expected');
            } catch (WriteNotFoundException $exception) {
                self::assertSame(['type' => 'domain', 'id' => '2'], $exception->toError()['meta']);
            }

            // DELETE /certificates/1/domains/2: id ресурса парсер взял из пути, предка — планировщик
            $route = self::getDomainRoute(certificate_id: 1, domain_id: 2);
            $statements = [new DeleteDocumentParser()->parse(route: $route)];
            self::assertSame(2, $statements[0]->identity->id);
            $builder->getRoot(plan: new WritePlanner()->plan(resource: DomainResource::class, statements: $statements, route: $route), statements: $statements)->execute();
            self::assertSame([1, 3], $pdo->query('select id from domains where certificate_id = 1 order by id')->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testUpdateTakesTheIdFromTheRoute(): void
    {
        $route = self::getDomainRoute(certificate_id: 1, domain_id: 2);
        $operation = new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'domain', 'id' => '2', 'attributes' => ['is_primary' => true]]],
            route: $route,
        );
        self::assertSame(DomainResource::class, $operation->resource);
        self::assertSame(2, $operation->identity->id);

        // id документа обязан совпасть с адресом
        try {
            new UpdateDocumentParser()->parse(
                document: ['data' => ['type' => 'domain', 'id' => '3', 'attributes' => ['is_primary' => true]]],
                route: $route,
            );
            self::fail('InvalidDocumentException expected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('409', $exception->toError()['status']);
        }
    }

    public function testPathToCollectionNamesNoResourceToChange(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('names no resource to update or delete');
        new DeleteDocumentParser()->parse(
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: DomainResource::class,
                    ),
                ],
            ),
        );
    }

    /**
     * @return list<WriteOperation>
     */
    private static function getPoint(): array
    {
        return new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: PointResource::class)]),
            document: ['data' => ['type' => 'point', 'attributes' => ['level' => 3]]],
        );
    }

    /**
     * План `POST /sensors/{sensor_id}/calibrations/{calibration_id}/points`.
     */
    private static function getPointsPlan(int $sensor_id, int $calibration_id): WriteRootNode
    {
        return new WritePlanner()->plan(
            resource: PointResource::class,
            statements: self::getPoint(),
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: SensorResource::class,
                        id: $sensor_id,
                    ),
                    new RouteSegment(
                        resource: CalibrationResource::class,
                        id: $calibration_id,
                    ),
                    new RouteSegment(
                        resource: PointResource::class,
                    ),
                ],
            ),
        );
    }

    private function getPointsWriter(int $sensor_id, int $calibration_id): WriteRootWriter
    {
        return new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: new ArrayContainer(
                services: [new SensorResource(), new CalibrationResource(), new PointResource()],
            ),
        )->getRoot(plan: self::getPointsPlan(sensor_id: $sensor_id, calibration_id: $calibration_id), statements: self::getPoint());
    }

    /**
     * Путь `/certificates/{certificate_id}/domains/{domain_id}`.
     */
    private static function getDomainRoute(int $certificate_id, int $domain_id): RoutePath
    {
        return RoutePath::ofResource(
            segments: [
                new RouteSegment(
                    resource: CertificateResource::class,
                    id: $certificate_id,
                ),
                new RouteSegment(
                    resource: DomainResource::class,
                    id: $domain_id,
                ),
            ],
        );
    }
}
