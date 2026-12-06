<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Права водителя.
 */
#[ResourceAttribute('id', column: LicensesEntity::ID)]
#[ResourceAttribute('number', column: LicensesEntity::NUMBER)]
final class LicenseResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'license';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return LicensesEntity::class;
    }
}
