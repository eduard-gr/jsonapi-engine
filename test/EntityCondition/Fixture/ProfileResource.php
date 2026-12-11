<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Профиль с двумя компонентами из одной таблицы (связи 1-1): `map` и `tracking` читаются тем же запросом, что профиль.
 */
#[ResourceAttribute('id', column: ProfilesEntity::ID)]
#[ResourceAttribute('login', column: ProfilesEntity::LOGIN)]
final class ProfileResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'profile';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'map' => new OneToOne(
                resource: MapResource::class,
                relation: [ProfilesEntity::ID, MapComponentEntity::USER_PROFILE_ID],
            ),
            'tracking' => new OneToOne(
                resource: TrackingResource::class,
                relation: [ProfilesEntity::ID, TrackingComponentEntity::USER_PROFILE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return ProfilesEntity::class;
    }
}
