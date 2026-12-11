<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Model\RowLock;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\CalibrationResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\CalibrationsEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\EntityOnForeignSource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\PointResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\PointsEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\ProbeNoteResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\ProbeNotesEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\ProbeReadingResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\ProbeReadingsEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\ProbeResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\ProbesEntity;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\SensorResource;
use Ggs\JsonApiEngine\Test\EntityLock\Fixture\SensorsEntity;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Параметр `lock` атрибута `#[Entity]`: блокировать ли строки таблицы, когда движок читает их перед записью —
 * родителя вложенного маршрута (`FOR KEY SHARE`) и детей владельца при записи списка связи «один ко многим»
 * (`FOR UPDATE`). Сущность без атрибута блокируется, с `RowLock::None` — читается обычным `SELECT`.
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
        $this->pdo->exec('create table probes (id integer primary key, name text not null)');
        $this->pdo->exec('create table probe_notes (id integer primary key, probe_id integer not null, text text not null)');
        $this->pdo->exec('create table probe_readings (id integer primary key, probe_id integer not null, value integer not null)');
        $this->pdo->exec("insert into probes (id, name) values (1, 'north')");
        $this->pdo->exec("insert into probe_notes (id, probe_id, text) values (10, 1, 'kept'), (11, 1, 'unlisted')");
        $this->pdo->exec('insert into probe_readings (id, probe_id, value) values (20, 1, 7), (21, 1, 8)');
    }

    public function testLockIsDeclaredByEntity(): void
    {
        self::assertSame(RowLock::None, SensorsEntity::getLock());
        // Без атрибута — блокировка по умолчанию
        self::assertSame(RowLock::ForUpdate, CalibrationsEntity::getLock());
        self::assertSame(RowLock::None, ProbeNotesEntity::getLock());
        self::assertSame(RowLock::ForUpdate, ProbeReadingsEntity::getLock());
        $entities = [
            SensorsEntity::class,
            CalibrationsEntity::class,
            PointsEntity::class,
            ProbesEntity::class,
            ProbeNotesEntity::class,
            ProbeReadingsEntity::class,
        ];
        foreach ($entities as $entity) {
            $entity::validate();
        }
        $resources = [
            SensorResource::class,
            CalibrationResource::class,
            PointResource::class,
            ProbeResource::class,
            ProbeNoteResource::class,
            ProbeReadingResource::class,
        ];
        foreach ($resources as $resource) {
            $resource::validate();
        }
    }

    public function testParentWithoutLockIsCheckedByPlainSelect(): void
    {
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
        $writer = $this->getPointsWriter(lock: false);
        self::assertFalse($writer->explain()['route']['lock']);
        self::assertSame([50], array_column($writer->execute(), 'calibration_id'));
    }

    public function testChildrenWithoutLockAreReadByPlainSelect(): void
    {
        // Сущность заметок от блокировки отказалась: чтение детей проходит и на SQLite, неназванная заметка удалена
        $this->getProbeWriter(name: 'notes', type: 'probe-note', id: 10)->execute();
        self::assertSame([10], $this->pdo->query('select id from probe_notes order by id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testListedChildWithoutLockIsStillChecked(): void
    {
        // Без блокировки список по-прежнему сверяется: показание 20 — не заметка зонда
        $this->expectException(WriteNotFoundException::class);
        $this->getProbeWriter(name: 'notes', type: 'probe-note', id: 20)->execute();
    }

    public function testChildrenAreLockedByDefault(): void
    {
        // Запрос с FOR UPDATE на SQLite не разбирается — значит, блокировка действительно в запросе; выключатель
        // сборщика (lock: false) на чтение детей не действует
        try {
            $this->getProbeWriter(name: 'readings', type: 'probe-reading', id: 20)->execute();
            self::fail('SQLite must reject FOR UPDATE');
        } catch (PDOException) {
            self::assertSame([20, 21], $this->pdo->query('select id from probe_readings order by id')->fetchAll(PDO::FETCH_COLUMN));
        }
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
            schema: DeclaredSchema::of(resource: CalibrationResource::class),
            document: ['data' => ['type' => 'calibration', 'attributes' => ['value' => 7]]],
        );
        $plan = new WritePlanner()->plan(
            resource: CalibrationResource::class,
            statements: $statements,
            schema: DeclaredSchema::ofPath(steps: [[SensorResource::class, $sensor_id], [CalibrationResource::class, null]]),
        );

        return $this->getBuilder(lock: $lock)->getRoot(plan: $plan, statements: $statements);
    }

    private function getPointsWriter(bool $lock): WriteRootWriter
    {
        $statements = new InsertDocumentParser()->parse(
            schema: DeclaredSchema::of(resource: PointResource::class),
            document: ['data' => ['type' => 'point', 'attributes' => ['level' => 3]]],
        );
        $plan = new WritePlanner()->plan(
            resource: PointResource::class,
            statements: $statements,
            schema: DeclaredSchema::ofPath(steps: [[CalibrationResource::class, 50], [PointResource::class, null]]),
        );

        return $this->getBuilder(lock: $lock)->getRoot(plan: $plan, statements: $statements);
    }

    /**
     * `PATCH /probes/1` со списком связи из одного существующего ребёнка: второй ребёнок зонда не назван.
     */
    private function getProbeWriter(string $name, string $type, int $id): WriteRootWriter
    {
        $schema = DeclaredSchema::ofAddress(resource: ProbeResource::class, id: '1');
        $statement = new UpdateDocumentParser()->parse(
            document: [
                'data' => [
                    'type' => 'probe',
                    'id' => '1',
                    'relationships' => [$name => ['data' => [['type' => $type, 'id' => (string) $id]]]],
                ],
            ],
            schema: $schema,
        );
        $plan = new WritePlanner()->plan(
            resource: ProbeResource::class,
            statements: [$statement],
            schema: $schema,
        );

        return $this->getBuilder(lock: false)->getRoot(plan: $plan, statements: [$statement]);
    }

    private function getBuilder(bool $lock): WriterBuilder
    {
        return new WriterBuilder(
            pdo: $this->pdo,
            lock: $lock,
            container: new ArrayContainer(
                services: [
                    new SensorResource(),
                    new CalibrationResource(pdo: $this->pdo),
                    new PointResource(pdo: $this->pdo),
                    new ProbeResource(pdo: $this->pdo),
                    new ProbeNoteResource(pdo: $this->pdo),
                    new ProbeReadingResource(pdo: $this->pdo),
                ],
            ),
        );
    }
}
