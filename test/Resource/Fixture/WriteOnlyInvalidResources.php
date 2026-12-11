<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибки описания атрибута «только запись» для WriteOnlyAttributeTest: всё, что относится к чтению, такому атрибуту
 * не объявляется. Несколько классов в одном файле — подключается через `require_once`.
 */
abstract class WriteOnlyInvalidResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'device';
    }

    public static function getModel(): string
    {
        return DevicesEntity::class;
    }
}

#[ResourceAttribute('id', column: DevicesEntity::ID)]
#[ResourceAttribute('password', column: DevicesEntity::PASSWORD, mode: self::WRITE, filter: [Operator::Eq])]
final class WriteOnlyFilteredResource extends WriteOnlyInvalidResource
{
}

#[ResourceAttribute('id', column: DevicesEntity::ID)]
#[ResourceAttribute('password', column: DevicesEntity::PASSWORD, mode: self::WRITE, sort: true)]
final class WriteOnlySortedResource extends WriteOnlyInvalidResource
{
}

#[ResourceAttribute('id', column: DevicesEntity::ID)]
#[ResourceAttribute('password', column: DevicesEntity::PASSWORD, mode: self::WRITE | self::OPTIONAL)]
final class WriteOnlyOptionalResource extends WriteOnlyInvalidResource
{
}

#[ResourceAttribute('id', column: DevicesEntity::ID, mode: self::WRITE)]
#[ResourceAttribute('name', column: DevicesEntity::NAME)]
final class WriteOnlyPrimaryResource extends WriteOnlyInvalidResource
{
}

#[ResourceAttribute('id', column: DevicesEntity::ID)]
#[ResourceAttribute('password', column: DevicesEntity::PASSWORD, mode: self::OPTIONAL)]
final class NeitherReadNorWriteResource extends WriteOnlyInvalidResource
{
}
