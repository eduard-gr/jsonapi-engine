<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Объект — родитель вложенного маршрута `/assets/{id}/tags`. Фильтр по `id` не объявлен: один ресурс по адресу читается
 * без него.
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
            'tags' => new OneToMany(
                resource: AssetTagResource::class,
                relation: [AssetsEntity::ID, AssetTagsEntity::ASSET_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return AssetsEntity::class;
    }
}
