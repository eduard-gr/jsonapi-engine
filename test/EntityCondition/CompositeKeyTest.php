<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AccountMapComponentEntity;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AccountMapComponentResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AccountProfileResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AccountProfilesEntity;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Таблица с составным первичным ключом без суррогатной колонки: `pb_user_component`, ключ — (аккаунт, компонент).
 * Приём: часть ключа закрыта условием сущности (`getCondition()`: `pbcom_id = 70`), оставшаяся (`pbup_id`) уникальна
 * среди таких строк, объявлена `PRIMARY` и становится `id` ресурса. Настройки лежат в колонке типа `json`.
 * У аккаунта 101 есть карта (70) и трекинг (1200), у аккаунта 102 — только трекинг. База — SQLite в памяти.
 */
final class CompositeKeyTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table pb_user_profile (pbup_id integer primary key, pbup_login text not null)');
        $this->pdo->exec(
            'create table pb_user_component (pbup_id integer not null, pbcom_id integer not null default 70, pbucom_data text,'
            . ' primary key (pbup_id, pbcom_id))',
        );
        $this->pdo->exec("insert into pb_user_profile (pbup_id, pbup_login) values (101, 'anna'), (102, 'boris')");
        $this->pdo->exec(
            "insert into pb_user_component (pbup_id, pbcom_id, pbucom_data) values"
            . " (101, 70, '{\"map\": \"osm\", \"refresh\": 30}'), (101, 1200, '{\"interval\": 5}'), (102, 1200, '{\"interval\": 9}')",
        );
    }

    public function testDescriptionIsValid(): void
    {
        foreach ([AccountProfilesEntity::class, AccountMapComponentEntity::class] as $entity) {
            $entity::validate();
        }
        foreach ([AccountProfileResource::class, AccountMapComponentResource::class] as $resource) {
            $resource::validate();
        }
        self::assertSame(AccountMapComponentEntity::ACCOUNT_ID, AccountMapComponentResource::getPrimaryKeyColumnName());
    }

    /**
     * GET /accounts/101?include=map-component — id компонента равен id аккаунта
     */
    public function testComponentIsReadWithItsAccount(): void
    {
        $document = $this->getAccount(id: 101);

        self::assertSame(['id' => '101', 'type' => 'map-component'], $document['data']['relationships']['map-component']['data']);
        self::assertSame(
            [['id' => '101', 'type' => 'map-component', 'attributes' => ['settings' => ['map' => 'osm', 'refresh' => 30]]]],
            $document['included'],
        );

        // У аккаунта без карты связь пустая: его трекинг (другой компонент той же таблицы) картой не считается
        $document = $this->getAccount(id: 102);
        self::assertNull($document['data']['relationships']['map-component']['data']);
        self::assertSame([], $document['included']);
    }

    /**
     * PATCH /map-components/101 — UPDATE … WHERE pbup_id = 101 AND pbcom_id = 70
     */
    public function testUpdateTouchesOnlyRowOfItsComponent(): void
    {
        $this->expectErrorLog();
        $this->execute(resource: AccountMapComponentResource::class, statements: [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountMapComponentResource::class, id: '101')]),
            document: ['data' => ['type' => 'map-component', 'id' => '101', 'attributes' => ['settings' => ['map' => 'google', 'refresh' => 30]]]],
        )]);

        // Изменилась только строка компонента 70: трекинг того же аккаунта с тем же pbup_id не тронут
        self::assertSame(
            [
                ['pbcom_id' => 70, 'pbucom_data' => '{"map":"google","refresh":30}'],
                ['pbcom_id' => 1200, 'pbucom_data' => '{"interval": 5}'],
            ],
            $this->getRows('select pbcom_id, pbucom_data from pb_user_component where pbup_id = 101 order by pbcom_id'),
        );
    }

    public function testRowOfAnotherComponentIsNotFound(): void
    {
        // У аккаунта 102 строка в таблице есть, но это трекинг: карты с id 102 нет
        $this->expectErrorLog();
        try {
            $this->execute(resource: AccountMapComponentResource::class, statements: [new UpdateDocumentParser()->parse(
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountMapComponentResource::class, id: '102')]),
                document: ['data' => ['type' => 'map-component', 'id' => '102', 'attributes' => ['settings' => ['map' => 'google']]]],
            )]);
            self::fail('a row of another component must not be found');
        } catch (WriteNotFoundException) {
            self::assertSame(
                [['pbcom_id' => 1200, 'pbucom_data' => '{"interval": 9}']],
                $this->getRows('select pbcom_id, pbucom_data from pb_user_component where pbup_id = 102'),
            );
        }
    }

    /**
     * Создаётся компонент через аккаунт: PATCH /accounts/102 с новой картой в included. Клиент не присылает ни одной
     * части ключа: аккаунт движок берёт из связи, компонент — значение по умолчанию колонки в базе (вставка условие
     * сущности не применяет)
     */
    public function testComponentIsCreatedThroughItsAccount(): void
    {
        $this->expectErrorLog();
        $this->execute(resource: AccountProfileResource::class, statements: [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountProfileResource::class, id: '102')]),
            document: [
                'data' => [
                    'type' => 'account',
                    'id' => '102',
                    'relationships' => ['map-component' => ['data' => ['type' => 'map-component', 'lid' => 'm1']]],
                ],
                'included' => [['type' => 'map-component', 'lid' => 'm1', 'attributes' => ['settings' => ['map' => 'osm']]]],
            ],
        )]);

        self::assertSame(
            [
                ['pbcom_id' => 70, 'pbucom_data' => '{"map":"osm"}'],
                ['pbcom_id' => 1200, 'pbucom_data' => '{"interval": 9}'],
            ],
            $this->getRows('select pbcom_id, pbucom_data from pb_user_component where pbup_id = 102 order by pbcom_id'),
        );
        self::assertSame(['id' => '102', 'type' => 'map-component'], $this->getAccount(id: 102)['data']['relationships']['map-component']['data']);
    }

    public function testDeleteRemovesOnlyRowOfItsComponent(): void
    {
        $this->expectErrorLog();
        $this->execute(
            resource: AccountMapComponentResource::class,
            statements: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountMapComponentResource::class, id: '101')]))],
        );

        self::assertSame([['pbcom_id' => 1200]], $this->getRows('select pbcom_id from pb_user_component where pbup_id = 101'));
    }

    /**
     * @return array{data: array<string, mixed>, included: list<array<string, mixed>>}
     */
    private function getAccount(int $id): array
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AccountProfileResource::class, query_request: new QueryRequest(
                include: 'map-component',
            )),
            route: RoutePath::ofResource(
                segments: [
                    new RouteSegment(
                        resource: AccountProfileResource::class,
                        id: $id,
                    ),
                ],
            ),
        )['sql'];
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: self::getContainer(),
        );

        return json_decode(json_encode($builder->execute(plan: $plan), JSON_THROW_ON_ERROR), true);
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<WriteOperation>           $statements
     */
    private function execute(string $resource, array $statements): void
    {
        $builder = new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: self::getContainer(),
        );
        $builder->getRoot(plan: new WritePlanner()->plan(resource: $resource, statements: $statements), statements: $statements)->execute();
    }

    private static function getContainer(): ArrayContainer
    {
        return new ArrayContainer(
            services: [new AccountProfileResource(), new AccountMapComponentResource()],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}
