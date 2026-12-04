<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Объект с водителем через связку `asset_drivers`: связка присоединена к модели, связь `driver` — по её колонке.
 * Только чтение.
 */
#[ResourceAttribute('id', column: AssetsEntity::ID)]
#[ResourceAttribute('name', column: AssetsEntity::NAME)]
final class AssetResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'asset';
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
            'driver' => new ManyToOne(
                resource: DriverResource::class,
                relation: [AssetDriverRelationEntity::DRIVER_ID, DriversEntity::ID],
            ),
        ];
    }

    public static function getModel(): LeftJoin
    {
        return new LeftJoin(
            left: AssetsEntity::class,
            right: AssetDriverRelationEntity::class,
            relation: [AssetsEntity::ID, AssetDriverRelationEntity::ASSET_ID],
        );
    }
}
