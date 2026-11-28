<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write;

use Ggs\JsonApiEngine\Example\Resource\CertificateWithDetailResource;
use Ggs\JsonApiEngine\Parser\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\ResourceNotFoundException;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Test\Executor\Write\Fixture\PricedCertificateResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Документы, которые парсер раньше принимал молча (найдены враждебными запросами 2026-11-28): id корня PATCH не из
 * цифр, кривая пометка `meta` у элемента связи, значение атрибута — не скаляр. Каждый отклоняется до первого запроса.
 */
final class HostileDocumentTest extends TestCase
{
    /**
     * id из маршрута дальше становится целым: без проверки эти строки адресовали бы ресурс 1.
     */
    #[DataProvider('getBrokenIds')]
    public function testPatchRootIdMustBeDigits(string $id): void
    {
        $this->expectException(ResourceNotFoundException::class);
        new WriteDocumentParser()->update(
            document: ['data' => ['type' => 'certificate', 'id' => $id, 'attributes' => ['status' => 'ACTIVE']]],
            resource: CertificateWithDetailResource::class,
            id: $id,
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
        ];
    }

    /**
     * Кривая пометка — ошибка, а не «пометки нет»: иначе список стал бы полной заменой и удалил неназванных детей.
     */
    #[DataProvider('getBrokenMarkers')]
    public function testBrokenMarkerIsRejected(mixed $meta, string $pointer): void
    {
        try {
            new WriteDocumentParser()->update(
                document: ['data' => [
                    'type' => 'certificate',
                    'id' => '1',
                    'relationships' => ['domains' => ['data' => [['type' => 'domain', 'id' => '1', 'meta' => $meta]]]],
                ]],
                resource: CertificateWithDetailResource::class,
                id: '1',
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
        $parser = new WriteDocumentParser();

        // `meta` без `op` — пометки нет: список по-прежнему полная замена
        $update = $parser->update(
            document: self::getDomainsPatch(identifier: ['type' => 'domain', 'id' => '1', 'meta' => ['note' => 'x']]),
            resource: CertificateWithDetailResource::class,
            id: '1',
        );
        self::assertTrue($update->relationships['domains']->replace);

        // правильная пометка — частичное изменение
        $update = $parser->update(
            document: self::getDomainsPatch(identifier: ['type' => 'domain', 'id' => '1', 'meta' => ['op' => 'remove']]),
            resource: CertificateWithDetailResource::class,
            id: '1',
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
            new WriteDocumentParser()->update(
                document: ['data' => ['type' => 'certificate', 'id' => '1', 'attributes' => ['status' => $value]]],
                resource: CertificateWithDetailResource::class,
                id: '1',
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
        $update = new WriteDocumentParser()->update(
            document: ['data' => [
                'type' => PricedCertificateResource::TYPE,
                'id' => '1',
                'attributes' => ['price' => ['amount' => '10.00', 'currency' => 'EUR']],
            ]],
            resource: PricedCertificateResource::class,
            id: '1',
        );
        self::assertSame(['amount' => '10.00', 'currency' => 'EUR'], $update->attributes['price']);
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
