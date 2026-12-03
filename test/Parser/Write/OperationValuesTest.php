<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write;

use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Resource\InvalidAttributeException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Присланные значения операции: `AttributeValues` (атрибуты, методы с проверкой типа) и `ReferenceValues` (связи по
 * внешнему ключу).
 */
final class OperationValuesTest extends TestCase
{
    private const array VALUES = [
        'code' => 'X-1',
        'year' => 2026,
        'price' => 15.5,
        'is_primary' => false,
        'location' => ['latitude' => 1.5, 'longitude' => 2.5],
        'note' => null,
    ];

    public function testPresenceIsTheKeyNotTheValue(): void
    {
        $attributes = new AttributeValues(
            values: self::VALUES,
        );

        self::assertTrue($attributes->has('code'));
        // прислан со значением null — прислан
        self::assertTrue($attributes->has('note'));
        self::assertFalse($attributes->has('status'));
        self::assertFalse($attributes->isEmpty());
        self::assertSame(['code', 'year', 'price', 'is_primary', 'location', 'note'], $attributes->getNames());
        self::assertSame(self::VALUES, $attributes->toArray());
        self::assertTrue(new AttributeValues()->isEmpty());
    }

    public function testTypedMethodsReturnTheValue(): void
    {
        $attributes = new AttributeValues(
            values: self::VALUES,
        );

        self::assertSame('X-1', $attributes->getString('code'));
        self::assertSame(2026, $attributes->getInt('year'));
        self::assertSame(15.5, $attributes->getFloat('price'));
        // целое — тоже число: 2026 и 2026.0 в JSON не различаются
        self::assertSame(2026.0, $attributes->getFloat('year'));
        self::assertFalse($attributes->getBool('is_primary'));
        self::assertSame(['latitude' => 1.5, 'longitude' => 2.5], $attributes->getArray('location'));
        self::assertNull($attributes->getValue('note'));

        self::assertSame('X-1', $attributes->getNullableString('code'));
        self::assertSame(2026, $attributes->getNullableInt('year'));
        self::assertSame(15.5, $attributes->getNullableFloat('price'));
        self::assertFalse($attributes->getNullableBool('is_primary'));
        self::assertSame(['latitude' => 1.5, 'longitude' => 2.5], $attributes->getNullableArray('location'));
        self::assertNull($attributes->getNullableString('note'));
        self::assertNull($attributes->getNullableInt('note'));
        self::assertNull($attributes->getNullableFloat('note'));
        self::assertNull($attributes->getNullableBool('note'));
        self::assertNull($attributes->getNullableArray('note'));
    }

    /**
     * Значение не того типа — ошибка клиента с именем атрибута; приведения типов нет.
     */
    #[DataProvider('getWrongTypes')]
    public function testWrongTypeIsClientError(string $method, string $name, string $detail): void
    {
        $attributes = new AttributeValues(
            values: self::VALUES,
        );

        try {
            $attributes->{$method}($name);
            self::fail('InvalidAttributeException expected');
        } catch (InvalidAttributeException $exception) {
            self::assertSame($name, $exception->attribute);
            self::assertSame($detail, $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function getWrongTypes(): array
    {
        return [
            'string from integer' => ['getString', 'year', 'year must be a string'],
            'string from null' => ['getString', 'note', 'note must be a string'],
            'integer from string' => ['getInt', 'code', 'code must be an integer'],
            'integer from float' => ['getInt', 'price', 'price must be an integer'],
            'float from string' => ['getFloat', 'code', 'code must be a number'],
            'boolean from integer' => ['getBool', 'year', 'year must be a boolean'],
            'array from string' => ['getArray', 'code', 'code must be an object or a list'],
            'nullable string from integer' => ['getNullableString', 'year', 'year must be a string'],
            'nullable integer from string' => ['getNullableInt', 'code', 'code must be an integer'],
            'nullable float from boolean' => ['getNullableFloat', 'is_primary', 'is_primary must be a number'],
            'nullable boolean from string' => ['getNullableBool', 'code', 'code must be a boolean'],
            'nullable array from integer' => ['getNullableArray', 'year', 'year must be an object or a list'],
        ];
    }

    /**
     * Неприсланный атрибут — ошибка кода ресурса, а не клиента: опечатка в имени не становится `null` молча.
     */
    #[DataProvider('getMethods')]
    public function testAttributeThatIsNotSentFails(string $method): void
    {
        $attributes = new AttributeValues(
            values: self::VALUES,
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('attribute status is not sent');
        $attributes->{$method}('status');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function getMethods(): array
    {
        return [
            'getValue' => ['getValue'],
            'getString' => ['getString'],
            'getInt' => ['getInt'],
            'getFloat' => ['getFloat'],
            'getBool' => ['getBool'],
            'getArray' => ['getArray'],
            'getNullableString' => ['getNullableString'],
            'getNullableInt' => ['getNullableInt'],
            'getNullableFloat' => ['getNullableFloat'],
            'getNullableBool' => ['getNullableBool'],
            'getNullableArray' => ['getNullableArray'],
        ];
    }

    public function testReferences(): void
    {
        $provider = new PersistentIdentity(
            id: 3,
        );
        $references = new ReferenceValues(
            values: ['provider' => $provider, 'owner' => null],
        );

        self::assertTrue($references->has('provider'));
        // прислана с целью null (связь очищается) — прислана
        self::assertTrue($references->has('owner'));
        self::assertFalse($references->has('vendor'));
        self::assertFalse($references->isEmpty());
        self::assertSame(['provider', 'owner'], $references->getNames());
        self::assertSame(['provider' => $provider, 'owner' => null], $references->toArray());
        self::assertSame($provider, $references->getIdentity('provider'));
        self::assertSame(3, $references->getId('provider'));
        self::assertNull($references->getIdentity('owner'));
        self::assertNull($references->getId('owner'));
        self::assertTrue(new ReferenceValues()->isEmpty());
    }

    public function testReferenceThatIsNotSentFails(): void
    {
        $references = new ReferenceValues(
            values: [],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('reference vendor is not sent');
        $references->getId('vendor');
    }
}
