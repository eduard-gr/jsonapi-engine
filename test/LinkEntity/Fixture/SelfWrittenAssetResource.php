<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Та же модель со связкой, ресурс изменяет себя сам (`UpdateInterface`): движок таблицы не пишет, описание верное.
 */
#[ResourceAttribute('id', column: AssetsEntity::ID)]
#[ResourceAttribute('name', column: AssetsEntity::NAME)]
final class SelfWrittenAssetResource extends AbstractResource implements UpdateInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'asset';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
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

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        return [AssetsEntity::ID => $operation->identity->id];
    }
}
