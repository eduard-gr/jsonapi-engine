<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Водитель — цель связи `asset.driver`.
 */
#[ResourceAttribute('id', column: DriversEntity::ID)]
#[ResourceAttribute('full_name', column: DriversEntity::FULL_NAME)]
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

    public static function getModel(): string
    {
        return DriversEntity::class;
    }
}
