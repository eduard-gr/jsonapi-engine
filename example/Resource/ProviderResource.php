<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Entity\ProvidersEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `provider`: справочник `providers` (QUERY4), загружается PreloadReader.
 */
#[ResourceAttribute('id', column: ProvidersEntity::ID)]
#[ResourceAttribute('name', column: ProvidersEntity::NAME)]
#[ResourceAttribute('website', column: ProvidersEntity::WEBSITE)]
#[ResourceAttribute('created_at', column: ProvidersEntity::CREATED_AT)]
final class ProviderResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'provider';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return ProvidersEntity::class;
    }
}
