<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteInvalidAttributeException;
use Ggs\JsonApiEngine\Executor\Write\ManualResourceDeserializer;
use Ggs\JsonApiEngine\Executor\Write\ResourceDeserializer;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Executor\Select\Fixture\VoucherResource;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\BrokenDeserializeResource;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\DatedCertificateResource;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\HalfWrittenCertificateResource;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\PricedCertificateResource;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\SelfUpdatedCertificateResource;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../example/db/connection.php';

/**
 * Десериализация — строка «колонка модели → значение» из данных операции: по описанию ресурса
 * (`ResourceDeserializer`) и методом `deserialize()` ресурса (`ManualResourceDeserializer`, интерфейс
 * `DeserializeInterface`); выбор между ними в `WriterBuilder`; правила `AbstractResource::validate()` для составного атрибута.
 */
final class ResourceDeserializerTest extends TestCase
{
    public function testRowIsBuiltFromDescription(): void
    {
        $deserializer = new ResourceDeserializer(
            resource: new CertificateResource(),
        );

        // только присланное: атрибут — в свою колонку, связь по внешнему ключу — id цели, null — NULL
        self::assertSame(
            ['code' => 'X-1', 'provider_id' => 3],
            $deserializer->getRow(
                attributes: new AttributeValues(
                    values: ['code' => 'X-1'],
                ),
                references: new ReferenceValues(
                    values: ['provider' => new PersistentIdentity(
                        id: 3,
                    )],
                ),
                link: [],
                id: 1,
            ),
        );
        self::assertSame(
            ['provider_id' => null],
            $deserializer->getRow(
                attributes: new AttributeValues(
                    values: [],
                ),
                references: new ReferenceValues(
                    values: ['provider' => null],
                ),
                link: [],
                id: 1,
            ),
        );
    }

    public function testCompositeAttributeIsNotWrittenFromDescription(): void
    {
        // у VoucherResource составной validity и нет DeserializeInterface: разложить значение по колонкам некому
        $deserializer = new ResourceDeserializer(
            resource: new VoucherResource(),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('composite attribute validity can not be written without ' . DeserializeInterface::class);
        $deserializer->getRow(
            attributes: new AttributeValues(
                values: ['validity' => ['from' => '2026-01-01', 'to' => '2026-12-31']],
            ),
            references: new ReferenceValues(
                values: [],
            ),
            link: [],
            id: 1,
        );
    }

    /**
     * Ресурс, который строит строку сам, общий класс не принимает: разложить его по описанию значило бы молча
     * записать не то.
     */
    public function testGenericDeserializerRejectsResourceWithInterface(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('implements ' . DeserializeInterface::class . ': use ' . ManualResourceDeserializer::class);
        new ResourceDeserializer(
            resource: new PricedCertificateResource(),
        );
    }

    public function testResourceRejectsValueWithInvalidAttributeException(): void
    {
        $deserializer = new ManualResourceDeserializer(
            resource: new PricedCertificateResource(),
        );

        try {
            $deserializer->getRow(
                attributes: new AttributeValues(
                    values: ['price' => 'abc'],
                ),
                references: new ReferenceValues(
                    values: [],
                ),
                link: [],
                id: 1,
            );
            self::fail('InvalidAttributeException expected');
        } catch (InvalidAttributeException $exception) {
            self::assertSame('price', $exception->attribute);
            self::assertSame('price must be an object with amount and currency', $exception->getMessage());
        }
    }

    /**
     * Плохое значение в документе: ресурс называет атрибут, развилка места добавляет тип и id ресурса — клиенту 400,
     * а не 500.
     */
    public function testInvalidValueBecomesClientError(): void
    {
        $pdo = getPDO();
        $statement = new UpdateDocumentParser()->parse(
            document: ['data' => [
                'type' => PricedCertificateResource::getType(),
                'id' => '1',
                'attributes' => ['price' => 'abc'],
            ]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: PricedCertificateResource::class, id: '1')]),
        );
        $plan = new WritePlanner()->plan(resource: PricedCertificateResource::class, statements: [$statement]);
        $writer = new WriterBuilder(
            pdo: $pdo,
            lock: false,
            container: new ArrayContainer(
                services: [new PricedCertificateResource()],
            ),
        )->getRoot(plan: $plan, statements: [$statement]);

        try {
            $writer->execute();
            self::fail('WriteInvalidAttributeException expected');
        } catch (WriteInvalidAttributeException $exception) {
            self::assertSame(
                [
                    'status' => '400',
                    'title' => 'Invalid attribute',
                    'detail' => 'price must be an object with amount and currency',
                    'meta' => ['type' => 'priced-certificate', 'id' => '1', 'attribute' => 'price'],
                ],
                $exception->toError(),
            );
            self::assertInstanceOf(InvalidAttributeException::class, $exception->getPrevious());
        }
    }

    public function testResourceDeserializeMethodBuildsTheRow(): void
    {
        $deserializer = new ManualResourceDeserializer(
            resource: new PricedCertificateResource(),
        );

        self::assertSame(
            ['code' => 'P-1', 'nominal' => '15.50', 'currency' => 'EUR'],
            $deserializer->getRow(
                attributes: new AttributeValues(
                    values: ['code' => 'P-1', 'price' => ['amount' => '15.50', 'currency' => 'EUR']],
                ),
                references: new ReferenceValues(
                    values: [],
                ),
                link: [],
                id: 1,
            ),
        );
        // не прислано — в строке нет
        self::assertSame([], $deserializer->getRow(
            attributes: new AttributeValues(
                values: [],
            ),
            references: new ReferenceValues(
                values: [],
            ),
            link: [],
            id: 1,
        ));
        // контекст операции доходит до метода: значение по умолчанию — только при вставке
        self::assertSame(
            ['currency' => 'RUB', 'code' => 'P-2'],
            $deserializer->getRow(
                attributes: new AttributeValues(
                    values: ['code' => 'P-2'],
                ),
                references: new ReferenceValues(
                    values: [],
                ),
                link: [],
                id: null,
            ),
        );
    }

    public function testManualDeserializerNeedsDeserializeInterface(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not implement ' . DeserializeInterface::class);
        new ManualResourceDeserializer(
            resource: new CertificateResource(),
        );
    }

    public function testColumnOutsideOfModelFails(): void
    {
        $deserializer = new ManualResourceDeserializer(
            resource: new BrokenDeserializeResource(),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('deserialize() returned no_such_column');
        $deserializer->getRow(
            attributes: new AttributeValues(
                values: ['code' => 'X'],
            ),
            references: new ReferenceValues(
                values: [],
            ),
            link: [],
            id: 1,
        );
    }

    /**
     * `PATCH` ресурса с `DeserializeInterface` через весь конвейер: сборщик даёт писателю `ManualResourceDeserializer`,
     * составной атрибут записывается в обе колонки.
     */
    public function testBuilderPicksManualDeserializerAndWritesCompositeAttribute(): void
    {
        $pdo = getPDO();
        $statement = new UpdateDocumentParser()->parse(
            document: ['data' => [
                'type' => PricedCertificateResource::getType(),
                'id' => '1',
                'attributes' => ['price' => ['amount' => '777.00', 'currency' => 'EUR']],
            ]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: PricedCertificateResource::class, id: '1')]),
        );
        $plan = new WritePlanner()->plan(resource: PricedCertificateResource::class, statements: [$statement]);
        $builder = new WriterBuilder(
            pdo: $pdo,
            lock: false,
            container: new ArrayContainer(
                services: [new PricedCertificateResource()],
            ),
        );

        self::assertSame(
            ManualResourceDeserializer::class,
            $builder->build(plan: $plan->input)->explain()['update']['deserializer'],
        );

        // Исполнители пишут каждый запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        $pdo->beginTransaction();
        try {
            $builder->getRoot(plan: $plan, statements: [$statement])->execute();
            $written = $pdo->query('select nominal, currency from certificates where id = 1')->fetch(PDO::FETCH_ASSOC);
        } finally {
            $pdo->rollBack();
        }
        self::assertEquals(['nominal' => 777, 'currency' => 'EUR'], $written);
    }

    /**
     * Дату и время, которые пишет сам движок, он проверяет до запроса: `date` — `ГГГГ-ММ-ДД`, `datetime` — RFC 3339 со
     * смещением. В строку идёт присланная строка; `null` не проверяется
     */
    public function testDateAndDateTimeAreCheckedByType(): void
    {
        $deserializer = new ResourceDeserializer(
            resource: new DatedCertificateResource(),
        );

        self::assertSame(
            ['created_at' => '2026-12-03T16:56:16+02:00'],
            $deserializer->getRow(
                attributes: new AttributeValues(values: ['created_at' => '2026-12-03T16:56:16+02:00']),
                references: new ReferenceValues(),
                link: [],
                id: 1,
            ),
        );
        self::assertSame(
            ['created_at' => null],
            $deserializer->getRow(
                attributes: new AttributeValues(values: ['created_at' => null]),
                references: new ReferenceValues(),
                link: [],
                id: 1,
            ),
        );
        self::assertSame(
            ['created_at' => '2026-12-03'],
            $deserializer->getRow(
                attributes: new AttributeValues(values: ['issued_on' => '2026-12-03']),
                references: new ReferenceValues(),
                link: [],
                id: 1,
            ),
        );

        foreach ([['created_at', '2026-12-03 16:56:16'], ['created_at', 1764773776], ['issued_on', '03.12.2026']] as [$name, $value]) {
            try {
                $deserializer->getRow(
                    attributes: new AttributeValues(values: [$name => $value]),
                    references: new ReferenceValues(),
                    link: [],
                    id: 1,
                );
                self::fail("{$name} must be rejected");
            } catch (InvalidAttributeException $exception) {
                self::assertSame($name, $exception->attribute);
            }
        }
    }

    public function testValidateRulesOfCompositeAttribute(): void
    {
        // оба интерфейса реализованы — составной атрибут можно и читать, и писать
        PricedCertificateResource::validate();

        try {
            VoucherResource::validate();
            self::fail('LogicException expected');
        } catch (LogicException $exception) {
            // без SerializeInterface составной атрибут не прочитать; запись ресурсу не разрешена вовсе
            // (getMethods() = 0), поэтому своего кода записи от него не требуется
            self::assertStringContainsString('attribute validity: composite attribute requires ' . SerializeInterface::class, $exception->getMessage());
            self::assertStringNotContainsString('can not be written', $exception->getMessage());
        }
    }

    /**
     * Составной атрибут пишет сам ресурс методом операции: `UpdateInterface` при разрешённом одном `UPDATE` —
     * описание верное, и парсер записи принимает объект. `DeserializeInterface` для этого не нужен
     */
    public function testCompositeAttributeWrittenByUpdateMethodIsValid(): void
    {
        SelfUpdatedCertificateResource::validate();

        $operation = new UpdateDocumentParser()->parse(
            document: ['data' => [
                'type' => 'self-updated-certificate',
                'id' => '1',
                'attributes' => ['price' => ['amount' => '777.00', 'currency' => 'EUR']],
            ]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfUpdatedCertificateResource::class, id: '1')]),
        );
        self::assertSame(['amount' => '777.00', 'currency' => 'EUR'], $operation->attributes->getArray('price'));
    }

    /**
     * Разрешена и вставка, а своего кода для неё нет: при вставке составной атрибут записать некому
     */
    public function testCompositeAttributeNeedsOwnCodeForEveryAllowedMethod(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'attribute price: composite attribute can not be written, declare mode: self::READ or implement '
            . DeserializeInterface::class . ' (or ' . InsertInterface::class . ' for INSERT)',
        );
        HalfWrittenCertificateResource::validate();
    }

    public function testMethodWithoutInterfaceIsAnError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('method serialize() is never called: implement ' . SerializeInterface::class);
        Fixture\SerializeWithoutInterfaceResource::validate();
    }
}
