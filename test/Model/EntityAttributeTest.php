<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model;

use Ggs\JsonApiEngine\Model\MetadataInterface;
use Ggs\JsonApiEngine\Test\Model\Fixture\Entity\ArrayColumnsEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Entity\DescribedComponentsEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\InvalidDescribed\DescribedLooseConstantEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\InvalidDescribed\DescribedTwiceEntity;
use LogicException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixture/InvalidDescribed.php';

/**
 * Описание колонок источника PHP-атрибутами `#[EntityAttribute]` над константами: `DataSource::getColumns()` у
 * источника без `COLUMNS`.
 */
final class EntityAttributeTest extends TestCase
{
    public function testColumnsAreReadFromConstantsInDeclarationOrder(): void
    {
        self::assertSame(
            [
                'id' => ['type' => MetadataInterface::INT, 'constraint' => MetadataInterface::PRIMARY],
                'certificate_id' => [
                    'type' => MetadataInterface::INT,
                    'constraint' => MetadataInterface::FOREIGN,
                    'references' => CertificatesEntity::class,
                ],
                'kind' => [
                    'type' => MetadataInterface::INT,
                    'column' => 'pbcom_id',
                    'mode' => MetadataInterface::READ | MetadataInterface::FIXED,
                    'value' => 70,
                ],
                'code' => ['type' => MetadataInterface::STRING, 'unique' => true],
                'note' => ['type' => MetadataInterface::STRING, 'nullable' => true, 'class' => \stdClass::class],
            ],
            DescribedComponentsEntity::getColumns(),
        );
        DescribedComponentsEntity::validate();
    }

    public function testEntityMethodsWorkOverAttributes(): void
    {
        self::assertSame('id', DescribedComponentsEntity::getPrimaryKeyColumnName());
        self::assertTrue(DescribedComponentsEntity::isUnique(DescribedComponentsEntity::CODE));
        self::assertFalse(DescribedComponentsEntity::isUnique(DescribedComponentsEntity::NOTE));
        self::assertSame('pbcom_id', DescribedComponentsEntity::getColumn(DescribedComponentsEntity::KIND));
        self::assertSame(['kind' => 70], DescribedComponentsEntity::getFixedValues());
    }

    public function testConstantArrayStillWorks(): void
    {
        self::assertSame(ArrayColumnsEntity::COLUMNS, ArrayColumnsEntity::getColumns());
        self::assertSame('caption', ArrayColumnsEntity::getColumn(ArrayColumnsEntity::TITLE));
        ArrayColumnsEntity::validate();
    }

    public function testBothDescriptionsAreRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('COLUMNS and #[EntityAttribute] are exclusive');
        DescribedTwiceEntity::validate();
    }

    public function testStringConstantWithoutAttributeIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('constant CODE: code is not in COLUMNS');
        DescribedLooseConstantEntity::validate();
    }
}
