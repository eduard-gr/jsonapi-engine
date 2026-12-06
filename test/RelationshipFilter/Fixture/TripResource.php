<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Рейс сотрудника.
 */
#[ResourceAttribute('id', column: TripsEntity::ID)]
#[ResourceAttribute('route', column: TripsEntity::ROUTE)]
final class TripResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'trip';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return TripsEntity::class;
    }
}
