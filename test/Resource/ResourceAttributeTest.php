<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Test\Resource\Fixture\ComputedDetailResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\DescribedCertificateResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\DescribedDetailResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\DescribedMissingColumnResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\DescribedNamelessResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\InheritedDetailResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\DescribedTwiceResource;
use LogicException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixture/DescribedInvalidResources.php';

/**
 * Описание атрибутов ресурса PHP-атрибутами над классом: `AbstractResource::getAttributes()` по умолчанию читает
 * `#[ResourceAttribute]`. Связи так не описываются — они в `getRelationships()` ресурса.
 */
final class ResourceAttributeTest extends TestCase
{
    public function testAttributesAreReadInWrittenOrder(): void
    {
        self::assertSame(
            ['id', 'buyer_email', 'recipient', 'template', 'greeting'],
            array_keys(DescribedDetailResource::getAttributes()),
        );
        DescribedDetailResource::validate();
        DescribedCertificateResource::validate();
    }

    public function testAttributeIsCompletedFromEntityColumn(): void
    {
        $attributes = DescribedDetailResource::getAttributes();

        // первичный ключ модели: тип и PRIMARY — из колонки
        self::assertSame(AbstractResource::INT, $attributes['id']->type);
        self::assertSame(AbstractResource::PRIMARY, $attributes['id']->constraint);
        self::assertSame(CertificateDetailsEntity::CERTIFICATE_ID, $attributes['id']->column);
        self::assertFalse($attributes['id']->nullable);

        // колонка не названа — одноимённая атрибуту; правила запроса остаются как записаны
        self::assertNull($attributes['buyer_email']->column);
        self::assertSame(AbstractResource::STRING, $attributes['buyer_email']->type);
        self::assertNull($attributes['buyer_email']->constraint);
        self::assertSame([Operator::Eq], $attributes['buyer_email']->filter);
        self::assertTrue($attributes['buyer_email']->sort);

        // nullable — из колонки
        self::assertTrue($attributes['recipient']->nullable);
        self::assertSame(AbstractResource::UPDATE, $attributes['recipient']->required);

        // свой тип не заменяется типом колонки (INT)
        self::assertSame(AbstractResource::STRING, $attributes['template']->type);
        self::assertSame(AbstractResource::READ, $attributes['template']->mode);
        self::assertTrue($attributes['template']->nullable);
    }

    public function testExplicitNullableOverridesColumn(): void
    {
        // колонка greeting_text допускает NULL, атрибут — нет
        self::assertFalse(DescribedDetailResource::getAttributes()['greeting']->nullable);
    }

    public function testSubclassWithoutOwnAttributesUsesParents(): void
    {
        self::assertEquals(DescribedDetailResource::getAttributes(), InheritedDetailResource::getAttributes());
        self::assertSame('certificate_id', InheritedDetailResource::getPrimaryKeyColumnName());
        InheritedDetailResource::validate();
    }

    public function testOwnMethodIsTakenAsWritten(): void
    {
        $attributes = ComputedDetailResource::getAttributes();

        self::assertSame(
            ['id', 'buyer_email', 'recipient', 'template', 'greeting', 'recipient_email'],
            array_keys($attributes),
        );
        // свой атрибут из сущности не дополняется: nullable не задан, хотя колонка NULL допускает
        self::assertNull($attributes['recipient_email']->nullable);
        self::assertNull($attributes['recipient_email']->name);
        ComputedDetailResource::validate();
    }

    public function testAttributeWithoutNameIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[ResourceAttribute] requires the attribute name');
        DescribedNamelessResource::getAttributes();
    }

    public function testAttributeDeclaredTwiceIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('attribute id is declared twice');
        DescribedTwiceResource::getAttributes();
    }

    public function testAttributeOverMissingColumnIsLeftForValidate(): void
    {
        // описание читается как записано, ошибку называет validate()
        self::assertNull(DescribedMissingColumnResource::getAttributes()['missing']->type);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('attribute missing');
        DescribedMissingColumnResource::validate();
    }
}
