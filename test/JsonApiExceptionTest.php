<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Ggs\JsonApiEngine\Executor\Exception\WriteConstraintException;
use Ggs\JsonApiEngine\Executor\Exception\WriteInvalidAttributeException;
use Ggs\JsonApiEngine\Executor\Exception\WriteInvalidOperationException;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Общий интерфейс отказов клиенту (`JsonApiExceptionInterface`): статус, машинный код причины и место отказа у
 * каждого исключения движка; нарушение ограничения базы — вид (`CHECK` в том числе) и имя ограничения.
 */
final class JsonApiExceptionTest extends TestCase
{
    /**
     * @return iterable<string, array{JsonApiExceptionInterface, int, ErrorReason, ?string}>
     */
    public static function getExceptions(): iterable
    {
        $pdo_exception = new PDOException('database text');

        yield 'query' => [
            new InvalidQueryException('Unknown filter x', 'filter[x]'),
            400, ErrorReason::InvalidQuery, 'filter[x]',
        ];
        yield 'route id' => [
            new ResourceNotFoundException(type: 'asset', parameter: 'id', value: 'abc'),
            404, ErrorReason::NotFound, 'id',
        ];
        yield 'document' => [
            new InvalidDocumentException(detail: 'unknown attribute x', pointer: '/data/attributes/x'),
            400, ErrorReason::InvalidDocument, '/data/attributes/x',
        ];
        yield 'document: method is not allowed' => [
            new InvalidDocumentException(detail: 'asset can not be created', pointer: '/data', status: '403'),
            403, ErrorReason::Forbidden, '/data',
        ];
        yield 'document: type mismatch' => [
            new InvalidDocumentException(detail: 'type does not match the route', pointer: '/data/type', status: '409'),
            409, ErrorReason::Conflict, '/data/type',
        ];
        yield 'read: not found' => [
            new SelectNotFoundException(type: 'asset', id: 5),
            404, ErrorReason::NotFound, null,
        ];
        yield 'write: not found' => [
            new WriteNotFoundException(type: 'asset', id: 5, detail: 'asset 5 not found'),
            404, ErrorReason::NotFound, null,
        ];
        yield 'write: attribute value' => [
            new WriteInvalidAttributeException(
                type: 'asset',
                identity: ['id' => '5'],
                attribute: 'vin',
                detail: 'vin must be 17 characters',
                previous: new InvalidAttributeException(attribute: 'vin', detail: 'vin must be 17 characters'),
            ),
            400, ErrorReason::InvalidAttribute, 'vin',
        ];
        yield 'write: operation refused by the resource' => [
            new WriteInvalidOperationException(
                type: 'asset',
                identity: [],
                detail: 'an asset has exactly one kind',
                previous: new InvalidOperationException(detail: 'an asset has exactly one kind'),
            ),
            400, ErrorReason::InvalidDocument, null,
        ];
        yield 'write: related resource is missing' => [
            new WriteConstraintException(constraint: WriteConstraintException::FOREIGN_KEY, status: '404', detail: 'd', previous: $pdo_exception),
            404, ErrorReason::RelatedNotFound, null,
        ];
        yield 'write: still referenced' => [
            new WriteConstraintException(constraint: WriteConstraintException::FOREIGN_KEY, status: '409', detail: 'd', previous: $pdo_exception),
            409, ErrorReason::StillReferenced, null,
        ];
        yield 'write: unique' => [
            new WriteConstraintException(constraint: WriteConstraintException::UNIQUE, status: '409', detail: 'd', previous: $pdo_exception),
            409, ErrorReason::NotUnique, null,
        ];
        yield 'write: not null' => [
            new WriteConstraintException(constraint: WriteConstraintException::NOT_NULL, status: '400', detail: 'd', previous: $pdo_exception),
            400, ErrorReason::MissingValue, null,
        ];
        yield 'write: check' => [
            new WriteConstraintException(constraint: WriteConstraintException::CHECK, status: '400', detail: 'd', previous: $pdo_exception),
            400, ErrorReason::CheckFailed, null,
        ];
    }

    #[DataProvider('getExceptions')]
    public function testCommonInterface(JsonApiExceptionInterface $exception, int $status, ErrorReason $reason, ?string $pointer): void
    {
        self::assertSame($status, $exception->getStatus());
        self::assertSame($reason, $exception->getReason());
        self::assertSame($pointer, $exception->getPointer());
        // Статус объекта ошибки JSON:API — тот же, строкой
        self::assertSame((string) $status, $exception->toError()['status']);
    }

    /**
     * @return iterable<string, array{string, string, string, ?string}>
     */
    public static function getPostgresErrors(): iterable
    {
        yield 'check' => [
            '23514',
            'SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "station" violates check constraint "station_location_check"',
            WriteConstraintException::CHECK,
            'station_location_check',
        ];
        yield 'not null' => [
            '23502',
            'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "name" of relation "station" violates not-null constraint',
            WriteConstraintException::NOT_NULL,
            'name',
        ];
        yield 'unique' => [
            '23505',
            'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "station_name_key"',
            WriteConstraintException::UNIQUE,
            'station_name_key',
        ];
        yield 'foreign key' => [
            '23503',
            'SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table "tag" violates foreign key constraint "tag_asset_id_fkey"',
            WriteConstraintException::FOREIGN_KEY,
            'tag_asset_id_fkey',
        ];
        // Сообщение не на английском: вид известен по SQLSTATE, имени нет
        yield 'localized message' => [
            '23514',
            'SQLSTATE[23514]: ОШИБКА:  новая строка в отношении «station» нарушает ограничение-проверку «station_location_check»',
            WriteConstraintException::CHECK,
            null,
        ];
    }

    #[DataProvider('getPostgresErrors')]
    public function testPostgresConstraintIsRecognized(string $state, string $message, string $constraint, ?string $name): void
    {
        $database_exception = new PDOException($message);
        // Код PDOException — строка SQLSTATE: через конструктор её не задать
        new \ReflectionProperty(PDOException::class, 'code')->setValue($database_exception, $state);

        $exception = WriteConstraintException::of(exception: $database_exception, is_delete: false);
        self::assertNotNull($exception);
        self::assertSame($constraint, $exception->constraint);
        self::assertSame($name, $exception->name);
        // Ресурс операции добавляется позже — имя ограничения при этом не теряется
        self::assertSame($name, $exception->withResource(type: 'station', identity: ['id' => '1'])->name);
        // Клиенту имя ограничения не отдаётся
        self::assertStringNotContainsString((string) ($name ?? 'station_location_check'), (string) json_encode($exception->toError()));
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function getSqliteStatements(): iterable
    {
        yield 'check' => ['insert into station (id, name, latitude) values (1, \'a\', 5.5)', WriteConstraintException::CHECK, 'station_location_check'];
        yield 'not null' => ['insert into station (id) values (1)', WriteConstraintException::NOT_NULL, 'station.name'];
        yield 'unique' => ['insert into station (id, name) values (1, \'taken\')', WriteConstraintException::UNIQUE, 'station.name'];
    }

    #[DataProvider('getSqliteStatements')]
    public function testSqliteConstraintIsRecognized(string $sql, string $constraint, ?string $name): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec(
            'create table station (id integer primary key, name text not null unique, latitude real, longitude real,'
            . ' constraint station_location_check check ((latitude is null) = (longitude is null)))',
        );
        $pdo->exec("insert into station (id, name) values (9, 'taken')");

        try {
            $pdo->exec($sql);
            self::fail('PDOException expected');
        } catch (PDOException $database_exception) {
            $exception = WriteConstraintException::of(exception: $database_exception, is_delete: false);
        }

        self::assertNotNull($exception);
        self::assertSame($constraint, $exception->constraint);
        self::assertSame($name, $exception->name);
    }
}
