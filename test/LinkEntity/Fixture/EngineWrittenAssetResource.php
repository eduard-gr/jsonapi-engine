<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибка описания: та же модель со связкой, но ресурс пишет движок — связку ему вставить нечем (нет ключа).
 */
#[ResourceAttribute('id', column: AssetsEntity::ID)]
#[ResourceAttribute('name', column: AssetsEntity::NAME)]
final class EngineWrittenAssetResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'asset';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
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
