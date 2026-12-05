<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Model\RowLock;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\CalibrationResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\CalibrationsEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\EntityOnForeignSource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\PointResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\PointsEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\SensorResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\SensorsEntity;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Параметр `lock` атрибута `#[Entity]`: блокировать ли строку таблицы, когда движок проверяет родителя вложенного
 * маршрута. Сущность без атрибута блокируется (`FOR KEY SHARE`), с `RowLock::None` — проверяется обычным `SELECT`.
 * База — SQLite в памяти: блокировок строк она не знает, поэтому запрос с блокировкой на ней падает, а без неё —
 * выполняется; это и отличает два случая при включённой блокировке сборщика.
 */
final class EntityLockTest extends TestCase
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
        $this->pdo->exec("insert into sensors (id, name) values (5, 'tank')");
        $this->pdo->exec('insert into calibrations (id, sensor_id, value) values (50, 5, 100)');
    }

    public function testLockIsDeclaredByEntity(): void
    {
        self::assertSame(RowLock::None, SensorsEntity::getLock());
        // Без атрибута — блокировка по умолчанию
        self::assertSame(RowLock::KeyShare, CalibrationsEntity::getLock());
        foreach ([SensorsEntity::class, CalibrationsEntity::class, PointsEntity::class] as $entity) {
            $entity::validate();
        }
        foreach ([SensorResource::class, CalibrationResource::class, PointResource::class] as $resource) {
            $resource::validate();
        }
    }

    public function testParentWithoutLockIsCheckedByPlainSelect(): void
    {
        $this->expectErrorLog();
        // Блокировка у сборщика включена, но сущность датчика от неё отказалась: запрос проходит и на SQLite
        $writer = $this->getCalibrationsWriter(lock: true, sensor_id: 5);
        self::assertFalse($writer->explain()['route']['lock']);
        self::assertSame([5], array_column($writer->execute(), 'sensor_id'));

        // Без блокировки родитель по-прежнему проверяется
        $this->expectException(WriteNotFoundException::class);
        $this->getCalibrationsWriter(lock: true, sensor_id: 999)->execute();
    }

    public function testParentIsLockedByDefault(): void
    {
        $writer = $this->getPointsWriter(lock: true);
        self::assertTrue($writer->explain()['route']['lock']);
        // Запрос с FOR KEY SHARE на SQLite не разбирается — значит, блокировка действительно в запросе
        try {
            $writer->execute();
            self::fail('SQLite must reject FOR KEY SHARE');
        } catch (PDOException) {
            self::assertSame([], $this->pdo->query('select id from points')->fetchAll());
        }
    }

    public function testBuilderSwitchTurnsEveryLockOff(): void
    {
        $this->expectErrorLog();
        $writer = $this->getPointsWriter(lock: false);
        self::assertFalse($writer->explain()['route']['lock']);
        self::assertSame([50], array_column($writer->execute(), 'calibration_id'));
    }

    public function testEntityAttributeIsNotForForeignSource(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[Entity] is supported only by');
        EntityOnForeignSource::validate();
    }

    private function getCalibrationsWriter(bool $lock, int $sensor_id): WriteRootWriter
    {
        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: CalibrationResource::class)]),
            document: ['data' => ['type' => 'calibration', 'attributes' => ['value' => 7]]],
        );
        $plan = new WritePlanner()->plan(
            resource: CalibrationResource::class,
            statements: $statements,
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: SensorResource::class,
                        id: $sensor_id,
                    ),
                    new RouteSegment(
                        resource: CalibrationResource::class,
                    ),
                ],
            ),
        );

        return $this->getBuilder(lock: $lock)->getRoot(plan: $plan, statements: $statements);
    }

    private function getPointsWriter(bool $lock): WriteRootWriter
    {
        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: PointResource::class)]),
            document: ['data' => ['type' => 'point', 'attributes' => ['level' => 3]]],
        );
        $plan = new WritePlanner()->plan(
            resource: PointResource::class,
            statements: $statements,
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: CalibrationResource::class,
                        id: 50,
                    ),
                    new RouteSegment(
                        resource: PointResource::class,
                    ),
                ],
            ),
        );

        return $this->getBuilder(lock: $lock)->getRoot(plan: $plan, statements: $statements);
    }

    private function getBuilder(bool $lock): WriterBuilder
    {
        return new WriterBuilder(
            pdo: $this->pdo,
            lock: $lock,
            container: new ArrayContainer(
                services: [new SensorResource(), new CalibrationResource(), new PointResource()],
            ),
        );
    }
}
