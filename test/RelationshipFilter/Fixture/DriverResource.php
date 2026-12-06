<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Водитель: необязательная связь 1-1 `license`; категория — с фильтром.
 */
#[ResourceAttribute('id', column: DriversEntity::ID)]
#[ResourceAttribute('category', column: DriversEntity::CATEGORY, filter: [Operator::Eq])]
final class DriverResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'driver';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'license' => new OneToOne(
                resource: LicenseResource::class,
                relation: [DriversEntity::ID, LicensesEntity::DRIVER_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return DriversEntity::class;
    }
}
