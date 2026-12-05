<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\DistanceUnit;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\EngineVehicleResource;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\LicenseEndAttribute;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\LocationAttribute;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\MismatchedResource;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\TypedVehicleResource;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\VehicleResource;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\VehiclesEntity;
use Ggs\JsonApiEngine\Test\ValueClass\Fixture\VinAttribute;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixture/InvalidValueClasses.php';

/**
 * Класс значения атрибута (`class` в `#[ResourceAttribute]`): при записи парсер строит из присланного значения объект
 * этого класса — перечисление, класс над одной колонкой, класс над двумя (составной атрибут, члены по именам).
 * Правило значения — в конструкторе; отказ — 400 с указателем на атрибут, до первого запроса. База — SQLite в памяти.
 */
final class ValueClassTest extends TestCase
{
    private const string VIN = 'WVWZZZ1JZXW000001';

    public function testDescriptionIsValid(): void
    {
        VehiclesEntity::validate();
        VehicleResource::validate();
        EngineVehicleResource::validate();
        $this->addToAssertionCount(1);
    }

    public function testResourceGetsReadyObjects(): void
    {
        $attributes = self::getAttributes(resource: VehicleResource::class, type: 'vehicle', attributes: [
            'name' => 'truck',
            'vin' => self::VIN,
            'distance_unit' => 'mi',
            'license_end' => '2030-05-01',
            // члены — в другом порядке; целое для вещественного параметра
            'location' => ['longitude' => 24, 'latitude' => 56.95],
        ]);

        $vin = $attributes->getObject('vin');
        self::assertInstanceOf(VinAttribute::class, $vin);
        self::assertSame(self::VIN, $vin->value);
        self::assertSame(DistanceUnit::Mile, $attributes->getObject('distance_unit'));
        $license_end = $attributes->getObject('license_end');
        self::assertInstanceOf(LicenseEndAttribute::class, $license_end);
        self::assertSame('2030-05-01', $license_end->value->format('Y-m-d'));
        // Один объект на обе колонки, члены разложены по именам параметров
        $location = $attributes->getObject('location');
        self::assertInstanceOf(LocationAttribute::class, $location);
        self::assertSame([56.95, 24.0], [$location->latitude, $location->longitude]);

        // Набор для записи — в порядке документа; атрибута без класса (name) в нём нет
        self::assertSame(
            [VinAttribute::class, DistanceUnit::class, LicenseEndAttribute::class, LocationAttribute::class],
            array_map(static fn(object $object): string => $object::class, $attributes->getObjects()),
        );
        // Присланные значения остаются доступны как прежде
        self::assertSame('truck', $attributes->getString('name'));
        self::assertSame(self::VIN, $attributes->getString('vin'));
    }

    public function testAttributeWithoutClassHasNoObject(): void
    {
        $attributes = self::getAttributes(resource: VehicleResource::class, type: 'vehicle', attributes: ['name' => 'truck']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('attribute name has no class');
        $attributes->getObject('name');
    }

    public function testNullIsNotAnObject(): void
    {
        $attributes = self::getAttributes(resource: VehicleResource::class, type: 'vehicle', attributes: [
            'vin' => self::VIN,
            'location' => null,
            'license_end' => null,
        ]);

        // Стирание — не объект с пустыми полями, а имя в списке стираемых
        self::assertNull($attributes->getNullableObject('location'));
        self::assertSame(['location', 'license_end'], $attributes->getNullNames());
        self::assertCount(1, $attributes->getObjects());

        $this->expectException(InvalidAttributeException::class);
        $attributes->getObject('location');
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function getRejectedValues(): iterable
    {
        yield 'rule of the class' => ['vin', 'short', 'VIN must be 17 characters'];
        yield 'type of the column' => ['vin', 5, 'vin must be a string'];
        yield 'unknown enum value' => ['distance_unit', 'parsec', 'distance_unit has an unknown value'];
        yield 'enum value of another type' => ['distance_unit', 1, 'distance_unit has an unknown value'];
        yield 'date in another notation' => ['license_end', '03.12.2026', 'license_end must be a calendar date: YYYY-MM-DD'];
        // правило класса с исключением из семейства LogicException — тоже отказ клиенту
        yield 'rule of the class over a date' => ['license_end', '1900-01-01', 'Invalid license expiry date'];
        yield 'composite: member is missing' => ['location', ['latitude' => 5.0], 'location.longitude is required'];
        yield 'composite: extra member' => [
            'location',
            ['latitude' => 5.0, 'longitude' => 6.0, 'height' => 1],
            'location.height is not a member of location',
        ];
        yield 'composite: member of another type' => ['location', ['latitude' => '5', 'longitude' => 6.0], 'location.latitude must be a number'];
        yield 'composite: member is null' => ['location', ['latitude' => null, 'longitude' => 6.0], 'location.latitude must be a number'];
        yield 'composite: a list' => ['location', [5.0, 6.0], 'location must be an object'];
        yield 'composite: a scalar' => ['location', 5.0, 'location must be an object'];
        yield 'composite: rule of the class' => ['location', ['latitude' => 95.0, 'longitude' => 6.0], 'Invalid location'];
    }

    #[DataProvider('getRejectedValues')]
    public function testBadValueIsRejectedByParser(string $name, mixed $value, string $detail): void
    {
        try {
            self::getAttributes(resource: VehicleResource::class, type: 'vehicle', attributes: [$name => $value]);
            self::fail('InvalidDocumentException expected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame(400, $exception->getStatus());
            self::assertSame("/data/attributes/{$name}", $exception->getPointer());
            self::assertSame($detail, $exception->getMessage());
        }
    }

    /**
     * Ресурс без своего кода записи: значение проверяет тот же класс, а в колонку движок пишет присланное
     */
    public function testEngineWrittenResourceIsCheckedByClass(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec(
            'create table vehicles (id integer primary key, name text not null, vin text not null, distance_unit text not null,'
            . ' license_end text, latitude real, longitude real)',
        );
        $builder = new WriterBuilder(
            pdo: $pdo,
            lock: false,
            container: new ArrayContainer(
                services: [new EngineVehicleResource()],
            ),
        );

        $this->expectErrorLog();
        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: EngineVehicleResource::class)]),
            document: ['data' => ['type' => 'engine-vehicle', 'attributes' => [
                'name' => 'truck',
                'vin' => self::VIN,
                'distance_unit' => 'km',
                'license_end' => '2030-05-01',
            ]]],
        );
        self::assertSame(DistanceUnit::Kilometer, $statements[0]->attributes->getObject('distance_unit'));
        $builder->getRoot(plan: new WritePlanner()->plan(resource: EngineVehicleResource::class, statements: $statements), statements: $statements)->execute();
        self::assertSame(
            [['vin' => self::VIN, 'distance_unit' => 'km', 'license_end' => '2030-05-01']],
            $pdo->query('select vin, distance_unit, license_end from vehicles')->fetchAll(),
        );

        // Плохое значение не доходит до базы: отказ при разборе
        try {
            new UpdateDocumentParser()->parse(
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: EngineVehicleResource::class, id: '1')]),
                document: ['data' => ['type' => 'engine-vehicle', 'id' => '1', 'attributes' => ['vin' => 'short']]],
            );
            self::fail('InvalidDocumentException expected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('VIN must be 17 characters', $exception->getMessage());
        }
        self::assertSame(self::VIN, $pdo->query('select vin from vehicles')->fetchColumn());
    }

    /**
     * Значение для класса приводится по `type` атрибута: дата над строковой колонкой приходит в конструктор датой
     */
    public function testValueIsCastByAttributeType(): void
    {
        TypedVehicleResource::validate();
        $attributes = self::getAttributes(resource: TypedVehicleResource::class, type: 'typed-vehicle', attributes: [
            'registered' => '2030-05-01',
        ]);

        $registered = $attributes->getObject('registered');
        self::assertInstanceOf(LicenseEndAttribute::class, $registered);
        self::assertSame('2030-05-01', $registered->value->format('Y-m-d'));
    }

    public function testInvalidDescriptionIsReported(): void
    {
        try {
            MismatchedResource::validate();
            self::fail('LogicException expected');
        } catch (LogicException $exception) {
            $message = $exception->getMessage();
            self::assertStringContainsString('attribute distance_unit: class ' . Fixture\PlainUnit::class . ' must be a backed enum', $message);
            self::assertStringContainsString('attribute vin: constructor of ' . VinAttribute::class . ': parameter value does not accept a value of column vin (int)', $message);
            self::assertStringContainsString('attribute altitude: constructor of ' . LocationAttribute::class . ' takes 2 parameters, the attribute has 1 columns', $message);
            self::assertStringContainsString('attribute latitude: class Missing\\LatitudeAttribute must be an existing class', $message);
            self::assertStringContainsString('attribute location: class ' . LocationAttribute::class . ' is never used: the attribute has no WRITE', $message);
        }
    }

    /**
     * Атрибуты операции PATCH ресурса 1.
     *
     * @param class-string<VehicleResource|EngineVehicleResource> $resource
     * @param array<string, mixed>                                $attributes
     */
    private static function getAttributes(string $resource, string $type, array $attributes): AttributeValues
    {
        return new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: $resource, id: '1')]),
            document: ['data' => ['type' => $type, 'id' => '1', 'attributes' => $attributes]],
        )->attributes;
    }
}
