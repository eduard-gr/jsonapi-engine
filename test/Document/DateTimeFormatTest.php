<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Document;

use Ggs\JsonApiEngine\Document\DateTimeFormat;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Test\FixedColumn\Fixture\AccountLogResource;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Формат атрибута `datetime` в документе: текст базы → RFC 3339 без пересчёта времени (`DateTimeFormat::format()`), и
 * настройка `ReaderBuilder`, которая доводит формат до ответа.
 */
final class DateTimeFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getValues(): iterable
    {
        yield 'PostgreSQL timestamptz' => ['2026-12-03 16:56:16.337755+02', '2026-12-03T16:56:16+02:00'];
        yield 'offset with minutes' => ['2026-12-03 16:56:16+05:30', '2026-12-03T16:56:16+05:30'];
        yield 'offset without colon' => ['2026-12-03 16:56:16-0330', '2026-12-03T16:56:16-03:30'];
        yield 'negative offset' => ['2026-12-03 16:56:16-08', '2026-12-03T16:56:16-08:00'];
        yield 'UTC as Z' => ['2026-12-03T16:56:16Z', '2026-12-03T16:56:16+00:00'];
        yield 'already RFC 3339' => ['2026-12-03T16:56:16+02:00', '2026-12-03T16:56:16+02:00'];
        // Смещения база не отдала — движок его не выдумывает
        yield 'without time zone' => ['2026-03-29 21:01:47', '2026-03-29T21:01:47'];
        yield 'without time zone, fraction' => ['2026-03-29 21:01:47.5', '2026-03-29T21:01:47'];
        // Не дата и время — как есть
        yield 'infinity' => ['infinity', 'infinity'];
        yield 'date only' => ['2026-03-29', '2026-03-29'];
        yield 'before Christ' => ['0044-03-15 12:00:00+00 BC', '0044-03-15 12:00:00+00 BC'];
    }

    #[DataProvider('getValues')]
    public function testRfc3339(string $value, string $expected): void
    {
        self::assertSame($expected, DateTimeFormat::Rfc3339->format($value));
        self::assertSame($value, DateTimeFormat::Database->format($value));
    }

    public function testReaderBuilderAppliesFormat(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('create table accounts (id integer primary key, login text not null, deleted_at text)');
        $pdo->exec("insert into accounts (id, login, deleted_at) values (1, 'anna', null), (3, 'clara', '2026-12-01 10:00:00.25+02')");
        $plan = new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: AccountLogResource::class, query_request: new QueryRequest()))['sql'];
        $container = new ArrayContainer(
            services: [new AccountLogResource()],
        );

        // По умолчанию — RFC 3339; пустое значение остаётся null
        $builder = new ReaderBuilder(
            pdo: $pdo,
            container: $container,
        );
        $document = json_decode((string) json_encode($builder->getDocument(plan: $plan)), true);
        self::assertSame(
            [null, '2026-12-01T10:00:00+02:00'],
            array_column(array_column($document['data'], 'attributes'), 'deleted_at'),
        );

        // Прежнее поведение — настройкой
        $builder = new ReaderBuilder(
            pdo: $pdo,
            container: $container,
            date_time_format: DateTimeFormat::Database,
        );
        $document = json_decode((string) json_encode($builder->getDocument(plan: $plan)), true);
        self::assertSame(
            [null, '2026-12-01 10:00:00.25+02'],
            array_column(array_column($document['data'], 'attributes'), 'deleted_at'),
        );
    }
}
