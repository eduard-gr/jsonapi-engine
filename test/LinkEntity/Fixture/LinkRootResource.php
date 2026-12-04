<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибка описания: связка — основной источник модели, первичного ключа у ресурса быть не может.
 */
#[ResourceAttribute('id', column: AssetDriverRelationEntity::ASSET_ID, constraint: self::PRIMARY)]
#[ResourceAttribute('driver_id', column: AssetDriverRelationEntity::DRIVER_ID)]
final class LinkRootResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'asset-driver';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return AssetDriverRelationEntity::class;
    }
}
