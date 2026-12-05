<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\AssetDriverRelationEntity;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\AssetResource;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\AssetsEntity;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\DriverResource;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\DriversEntity;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\EngineWrittenAssetResource;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\LinkRootResource;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\SelfWrittenAssetResource;
use Ggs\JsonApiEngine\Test\LinkEntity\Fixture\TwoPrimaryEntity;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Сущность-связка — таблица связей без первичного ключа (`asset_drivers`): её описание верно само по себе, она
 * участвует присоединённым звеном модели ресурса. Ключ требует тот, кто сущность использует: основной источник
 * модели и запись движком. База — SQLite в памяти.
 */
final class LinkEntityTest extends TestCase
{
    public function testLinkEntityIsValid(): void
    {
        self::assertFalse(AssetDriverRelationEntity::isPrimaryKeyDeclared());
        self::assertTrue(AssetsEntity::isPrimaryKeyDeclared());
        foreach ([AssetsEntity::class, DriversEntity::class, AssetDriverRelationEntity::class] as $entity) {
            $entity::validate();
        }
        // Читать через связку можно; писать своим кодом ресурса — тоже
        foreach ([AssetResource::class, DriverResource::class, SelfWrittenAssetResource::class] as $resource) {
            $resource::validate();
        }
    }

    public function testResourceIsReadThroughLinkEntity(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('create table assets (id integer primary key, name text not null)');
        $pdo->exec('create table drivers (id integer primary key, full_name text not null)');
        $pdo->exec('create table asset_drivers (asset_id integer not null unique, driver_id integer not null)');
        $pdo->exec("insert into assets (id, name) values (1, 'truck'), (2, 'van')");
        $pdo->exec("insert into drivers (id, full_name) values (7, 'Anna')");
        $pdo->exec('insert into asset_drivers (asset_id, driver_id) values (1, 7)');

        $builder = new ReaderBuilder(
            pdo: $pdo,
            container: new ArrayContainer(
                services: [new AssetResource(), new DriverResource()],
            ),
        );
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetResource::class, query_request: new QueryRequest(
                include: 'driver',
            )),
        )['sql'];
        $document = json_decode((string) json_encode($builder->getDocument(plan: $plan)), true);

        $relationships = array_column($document['data'], 'relationships', 'id');
        self::assertSame(['id' => '7', 'type' => 'driver'], $relationships['1']['driver']['data']);
        // У объекта без строки в связке водителя нет, сам объект на месте
        self::assertNull($relationships['2']['driver']['data']);
        self::assertSame(['Anna'], array_column(array_column($document['included'], 'attributes'), 'full_name'));
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function getInvalidDescriptions(): iterable
    {
        yield 'two primary keys' => [TwoPrimaryEntity::class, 'at most one PRIMARY column is allowed, found 2'];
        yield 'link entity as the main source' => [
            LinkRootResource::class,
            'main source ' . AssetDriverRelationEntity::class . ' has no PRIMARY column',
        ];
        yield 'link entity written by the engine' => [
            EngineWrittenAssetResource::class,
            AssetDriverRelationEntity::class . ' has no PRIMARY column and can not be written by the engine, implement '
            . InsertInterface::class,
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('getInvalidDescriptions')]
    public function testInvalidDescriptionIsRejected(string $class, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $class::validate();
    }
}
