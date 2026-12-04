<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Метка объекта. Атрибута `asset_id` у ресурса нет: под родителем метки отбираются по связи `asset.tags`.
 */
#[ResourceAttribute('id', column: AssetTagsEntity::ID)]
#[ResourceAttribute('tag', column: AssetTagsEntity::TAG, sort: true)]
final class AssetTagResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'asset-tag';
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
            'notes' => new OneToMany(
                resource: TagNoteResource::class,
                relation: [AssetTagsEntity::ID, TagNotesEntity::ASSET_TAG_ID],
            ),
            'asset' => new ManyToOne(
                resource: AssetResource::class,
                relation: [AssetTagsEntity::ASSET_ID, AssetsEntity::ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return AssetTagsEntity::class;
    }
}
