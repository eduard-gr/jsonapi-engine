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
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Write\EntityRouteParentNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\CalibrationResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\PointResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\SensorResource;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../example/db/connection.php';

/**
 * Маршрут при записи: путь ресурсов с именами аргументов получает планировщик (`WritePlanner::plan()` с `path`),
 * значения — сборщик (`WriterBuilder::getRoot()` с `arguments`), как у чтения. Путь из нескольких предков
 * проверяется одним запросом до первой записи; аргумент самого ресурса сверяется с id корневой операции.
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

    public function testPathBecomesChainOfRouteParents(): void
    {
        $plan = new WritePlanner()->plan(
            resource: PointResource::class,
            roots: self::getPoint(),
            path: [SensorResource::class => 'sensor_id', CalibrationResource::class => 'calibration_id', PointResource::class => null],
        );

        // Ближайший предок — родитель корня, в нём — его предок; значений в плане нет
        self::assertEquals(
            new EntityRouteParentNode(
                parent: CalibrationResource::class,
                argument: 'calibration_id',
                relation: ['id', 'calibration_id'],
                ancestor: new EntityRouteParentNode(
                    parent: SensorResource::class,
                    argument: 'sensor_id',
                    relation: ['id', 'sensor_id'],
                ),
            ),
            $plan->route,
        );
    }

    public function testInsertUnderTwoAncestors(): void
    {
        // Исполнители пишут каждый запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        $writer = $this->getPointsWriter(arguments: ['sensor_id' => 5, 'calibration_id' => 50]);

        $route = $writer->explain()['route'];
        self::assertSame(EntityRouteParentWriter::class, $route['node']);
        self::assertSame(50, $route['id']);
        self::assertSame(5, $route['ancestor']['id']);

        self::assertSame([50], array_column($writer->execute(), 'calibration_id'));
        self::assertSame([['calibration_id' => 50, 'level' => 3]], $this->pdo->query('select calibration_id, level from points')->fetchAll());
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function getBrokenChains(): iterable
    {
        // Калибровка 50 есть, но у датчика 5
        yield 'parent under another ancestor' => [['sensor_id' => 6, 'calibration_id' => 50]];
        yield 'unknown ancestor' => [['sensor_id' => 999, 'calibration_id' => 50]];
        yield 'unknown parent' => [['sensor_id' => 5, 'calibration_id' => 999]];
    }

    /**
     * @param array<string, int> $arguments
     */
    #[DataProvider('getBrokenChains')]
    public function testBrokenChainIsNotFoundBeforeTheFirstWrite(array $arguments): void
    {
        // Исполнители пишут каждый запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        try {
            $this->getPointsWriter(arguments: $arguments)->execute();
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            // Какое звено не сошлось, не выясняется: под этим путём нет родителя
            self::assertSame(['type' => 'calibration', 'id' => (string) $arguments['calibration_id']], $exception->toError()['meta']);
        }
        self::assertSame([], $this->pdo->query('select id from points')->fetchAll());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidArguments(): iterable
    {
        yield 'missing' => [['calibration_id' => 50], 'Route argument sensor_id is required by the plan and was not given'];
        yield 'not int' => [['sensor_id' => 5, 'calibration_id' => '50'], 'Route argument calibration_id must be int, got string'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('getInvalidArguments')]
    public function testInvalidArgumentIsBuildError(array $arguments, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $this->getPointsWriter(arguments: $arguments);
    }

    /**
     * @return iterable<string, array{class-string, array<class-string, ?string>, string}>
     */
    public static function getInvalidPaths(): iterable
    {
        yield 'path does not end with the resource' => [PointResource::class, [CalibrationResource::class => 'calibration_id'], 'must end with the resource of the entry point'];
        yield 'ancestor without an argument' => [PointResource::class, [CalibrationResource::class => null, PointResource::class => null], 'needs an argument name'];
        yield 'repeated argument name' => [PointResource::class, [SensorResource::class => 'id', CalibrationResource::class => 'id', PointResource::class => null], 'argument names must be unique'];
        yield 'no relationship' => [PointResource::class, [SensorResource::class => 'sensor_id', PointResource::class => null], 'no owner-side relationship'];
    }

    /**
     * @param class-string                 $resource
     * @param array<class-string, ?string> $path
     */
    #[DataProvider('getInvalidPaths')]
    public function testInvalidPathIsPlanError(string $resource, array $path, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        new WritePlanner()->plan(resource: $resource, roots: [], path: $path);
    }

    public function testResourceArgumentIsComparedWithTheOperation(): void
    {
        // Исполнители пишут каждый запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        $pdo = getPDO();
        $pdo->beginTransaction();
        try {
            // DELETE /certificates/1/domains/2: тот же путь, что у чтения, — с аргументом самого ресурса
            $roots = [new WriteDocumentParser()->delete(resource: DomainResource::class, id: '2')];
            $plan = new WritePlanner()->plan(
                resource: DomainResource::class,
                roots: $roots,
                path: [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id'],
            );
            self::assertSame('domain_id', $plan->argument);
            $builder = new WriterBuilder(
                pdo: $pdo,
                lock: false,
                container: new ArrayContainer(
                    services: ExampleResources::getAll(),
                ),
            );

            // id из адреса разошёлся с id операции — ошибка вызывающего кода
            try {
                $builder->getRoot(plan: $plan, data: $roots, arguments: ['certificate_id' => 1, 'domain_id' => 3]);
                self::fail('LogicException expected');
            } catch (LogicException $exception) {
                self::assertStringContainsString('Route argument domain_id = 3 is the id of the resource', $exception->getMessage());
            }

            // Домен 2 под сертификатом 2 не найден: принадлежность проверяет колонка связи в WHERE
            try {
                $builder->getRoot(plan: $plan, data: $roots, arguments: ['certificate_id' => 2, 'domain_id' => 2])->execute();
                self::fail('WriteNotFoundException expected');
            } catch (WriteNotFoundException $exception) {
                self::assertSame(['type' => 'domain', 'id' => '2'], $exception->toError()['meta']);
            }

            $builder->getRoot(plan: $plan, data: $roots, arguments: ['certificate_id' => 1, 'domain_id' => 2])->execute();
            self::assertSame([1, 3], $pdo->query('select id from domains where certificate_id = 1 order by id')->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testResourceArgumentDoesNotFitInsert(): void
    {
        $roots = new WriteDocumentParser()->insert(
            resource: DomainResource::class,
            document: ['data' => ['type' => 'domain', 'attributes' => ['domain_name' => 'r.test']]],
        );
        $plan = new WritePlanner()->plan(
            resource: DomainResource::class,
            roots: $roots,
            path: [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id'],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('every root operation must update or delete this resource');
        new WriterBuilder(
            pdo: getPDO(),
            lock: false,
            container: new ArrayContainer(
                services: ExampleResources::getAll(),
            ),
        )->getRoot(plan: $plan, data: $roots, arguments: ['certificate_id' => 1, 'domain_id' => 2]);
    }

    /**
     * @return list<WriteOperation>
     */
    private static function getPoint(): array
    {
        return new WriteDocumentParser()->insert(
            resource: PointResource::class,
            document: ['data' => ['type' => 'point', 'attributes' => ['level' => 3]]],
        );
    }

    /**
     * `POST /sensors/{sensor_id}/calibrations/{calibration_id}/points`.
     *
     * @param array<string, mixed> $arguments
     */
    private function getPointsWriter(array $arguments): WriteRootWriter
    {
        $roots = self::getPoint();
        $plan = new WritePlanner()->plan(
            resource: PointResource::class,
            roots: $roots,
            path: [SensorResource::class => 'sensor_id', CalibrationResource::class => 'calibration_id', PointResource::class => null],
        );

        return new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: new ArrayContainer(
                services: [new SensorResource(), new CalibrationResource(), new PointResource()],
            ),
        )->getRoot(plan: $plan, data: $roots, arguments: $arguments);
    }
}
