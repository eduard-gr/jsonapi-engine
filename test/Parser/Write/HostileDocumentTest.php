<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write;

use Ggs\JsonApiEngine\Example\Resource\CertificateWithDetailResource;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\PricedCertificateResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Документы, которые парсер раньше принимал молча (найдены враждебными запросами 2026-11-28): id не из цифр или
 * не в канонической записи (ведущие нули, больше 64 бит), документ не объектом, `lid` не строкой, кривая пометка `meta` у элемента
 * связи, значение атрибута — не скаляр. Каждый отклоняется до первого запроса.
 */
final class HostileDocumentTest extends TestCase
{
    /**
     * id из маршрута дальше становится целым: без проверки эти строки адресовали бы ресурс 1.
     */
    #[DataProvider('getBrokenIds')]
    public function testPatchRootIdMustBeCanonical(string $id): void
    {
        $this->expectException(ResourceNotFoundException::class);
        new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'certificate', 'id' => $id, 'attributes' => ['status' => 'ACTIVE']]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: $id)]),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function getBrokenIds(): array
    {
        return [
            'leading space' => [' 1'],
            'float' => ['1.0'],
            'sql' => ['1 OR 1=1'],
            'null byte' => ["1\0"],
            'negative' => ['-1'],
            'empty' => [''],
            'hex' => ['0x1'],
            'leading zero' => ['01'],
            'longer than 64 bits' => ['99999999999999999999'],
            'one above the maximum' => ['9223372036854775808'],
        ];
    }

    /**
     * Тело запроса — не объект JSON: 400 с указателем на корень документа, а не `TypeError`.
     */
    #[DataProvider('getBrokenDocuments')]
    public function testDocumentMustBeObject(mixed $document): void
    {
        try {
            new InsertDocumentParser()->parse(document: $document, route: RoutePath::ofCollection(segments: [new RouteSegment(resource: CertificateWithDetailResource::class)]));
            self::fail('a document that is not an object must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('', $exception->pointer);
        }
        try {
            new UpdateDocumentParser()->parse(document: $document, route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]));
            self::fail('a document that is not an object must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('', $exception->pointer);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function getBrokenDocuments(): array
    {
        return [
            'string' => ['tanks'],
            'number' => [2],
            'float' => [1.5],
            'true' => [true],
            'null' => [null],
        ];
    }

    #[DataProvider('getBrokenIds')]
    public function testDeleteRootIdMustBeCanonical(string $id): void
    {
        $this->expectException(ResourceNotFoundException::class);
        new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: $id)]));
    }

    public function testMaximumIdIsAccepted(): void
    {
        $delete = new DeleteDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: (string) PHP_INT_MAX)]),
        );
        self::assertSame(PHP_INT_MAX, $delete->identity->id);
    }

    /**
     * Ключ ресурса в документе — строка: у одного ресурса запись id должна быть одна, иначе `"1"` и `"001"` прошли бы
     * проверку повторов как разные ресурсы, а число длиннее 64 бит стало бы `PHP_INT_MAX`.
     */
    #[DataProvider('getNonCanonicalIds')]
    public function testRelationshipElementIdMustBeCanonical(mixed $id): void
    {
        try {
            new UpdateDocumentParser()->parse(
                document: self::getDomainsPatch(identifier: ['type' => 'domain', 'id' => $id]),
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
            );
            self::fail('a non-canonical id must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('/data/relationships/domains/data/0/id', $exception->pointer);
        }
    }

    #[DataProvider('getNonCanonicalIds')]
    public function testForeignKeyTargetIdMustBeCanonical(mixed $id): void
    {
        try {
            new UpdateDocumentParser()->parse(
                document: ['data' => [
                    'type' => 'certificate',
                    'id' => '1',
                    'relationships' => ['provider' => ['data' => ['type' => 'provider', 'id' => $id]]],
                ]],
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
            );
            self::fail('a non-canonical id must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('/data/relationships/provider/data', $exception->pointer);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function getNonCanonicalIds(): array
    {
        return [
            'leading zero' => ['01'],
            'leading zeros' => ['001'],
            'longer than 64 bits' => ['99999999999999999999'],
            'one above the maximum' => ['9223372036854775808'],
            'number' => [1],
        ];
    }

    public function testSameChildUnderTwoSpellingsIsRejected(): void
    {
        $this->expectException(InvalidDocumentException::class);
        new UpdateDocumentParser()->parse(
            document: ['data' => [
                'type' => 'certificate',
                'id' => '1',
                'relationships' => ['domains' => ['data' => [
                    ['type' => 'domain', 'id' => '1'],
                    ['type' => 'domain', 'id' => '001'],
                ]]],
            ]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
        );
    }

    /**
     * `lid` — непустая строка: список или объект в ключ ресурса не превратить.
     */
    #[DataProvider('getBrokenLocalIds')]
    public function testRelationshipElementLidMustBeString(mixed $lid): void
    {
        try {
            new UpdateDocumentParser()->parse(
                document: self::getDomainsPatch(identifier: ['type' => 'domain', 'lid' => $lid]),
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
            );
            self::fail('a lid that is not a string must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('/data/relationships/domains/data/0/lid', $exception->pointer);
        }
    }

    #[DataProvider('getBrokenLocalIds')]
    public function testIncludedLidMustBeString(mixed $lid): void
    {
        try {
            new UpdateDocumentParser()->parse(
                document: [
                    'data' => ['type' => 'certificate', 'id' => '1'],
                    'included' => [['type' => 'domain', 'lid' => $lid, 'attributes' => ['name' => 'a.example']]],
                ],
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
            );
            self::fail('a lid that is not a string must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('/included/0/lid', $exception->pointer);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function getBrokenLocalIds(): array
    {
        return [
            'list' => [['d1', 'd1']],
            'object' => [['x' => 'd1']],
            'number' => [7],
            'float' => [1.5],
            'true' => [true],
            'empty string' => [''],
        ];
    }

    /**
     * Кривая пометка — ошибка, а не «пометки нет»: иначе список стал бы полной заменой и удалил неназванных детей.
     */
    #[DataProvider('getBrokenMarkers')]
    public function testBrokenMarkerIsRejected(mixed $meta, string $pointer): void
    {
        try {
            new UpdateDocumentParser()->parse(
                document: ['data' => [
                    'type' => 'certificate',
                    'id' => '1',
                    'relationships' => ['domains' => ['data' => [['type' => 'domain', 'id' => '1', 'meta' => $meta]]]],
                ]],
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
            );
            self::fail('a broken marker must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame($pointer, $exception->pointer);
        }
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function getBrokenMarkers(): array
    {
        $element = '/data/relationships/domains/data/0';

        return [
            'meta is a string' => ['remove', "{$element}/meta"],
            'meta is a list' => [['remove'], "{$element}/meta"],
            'meta is null' => [null, "{$element}/meta"],
            'op is null' => [['op' => null], "{$element}/meta/op"],
            'op is unknown' => [['op' => 'drop'], "{$element}/meta/op"],
            'op is a list' => [['op' => ['remove']], "{$element}/meta/op"],
        ];
    }

    public function testMarkerRulesStayAsTheyWere(): void
    {

        // `meta` без `op` — пометки нет: список по-прежнему полная замена
        $update = new UpdateDocumentParser()->parse(
            document: self::getDomainsPatch(identifier: ['type' => 'domain', 'id' => '1', 'meta' => ['note' => 'x']]),
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
        );
        self::assertTrue($update->relationships['domains']->replace);

        // правильная пометка — частичное изменение
        $update = new UpdateDocumentParser()->parse(
            document: self::getDomainsPatch(identifier: ['type' => 'domain', 'id' => '1', 'meta' => ['op' => 'remove']]),
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
        );
        self::assertFalse($update->relationships['domains']->replace);
        self::assertInstanceOf(DeleteOperation::class, $update->relationships['domains']->children[0]);
    }

    /**
     * Значение, которое раскладывает по колонкам движок, — скаляр или null.
     */
    #[DataProvider('getNonScalarValues')]
    public function testNonScalarAttributeValueIsRejected(mixed $value): void
    {
        try {
            new UpdateDocumentParser()->parse(
                document: ['data' => ['type' => 'certificate', 'id' => '1', 'attributes' => ['status' => $value]]],
                route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
            );
            self::fail('a non-scalar value must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('/data/attributes/status', $exception->pointer);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function getNonScalarValues(): array
    {
        return [
            'list' => [['a', 'b']],
            'object' => [['x' => 1]],
            'empty list' => [[]],
        ];
    }

    public function testResourceWithItsOwnCodeTakesStructuredValues(): void
    {
        // Составной атрибут `price` разбирает `deserialize()` ресурса: объект в значении — его дело
        $update = new UpdateDocumentParser()->parse(
            document: ['data' => [
                'type' => PricedCertificateResource::getType(),
                'id' => '1',
                'attributes' => ['price' => ['amount' => '10.00', 'currency' => 'EUR']],
            ]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: PricedCertificateResource::class, id: '1')]),
        );
        self::assertSame(['amount' => '10.00', 'currency' => 'EUR'], $update->attributes->getArray('price'));
    }

    /**
     * PATCH /certificates/1 со связью `domains` из одного элемента.
     *
     * @param array<string, mixed> $identifier
     * @return array<string, mixed>
     */
    private static function getDomainsPatch(array $identifier): array
    {
        return ['data' => [
            'type' => 'certificate',
            'id' => '1',
            'relationships' => ['domains' => ['data' => [$identifier]]],
        ]];
    }
}
