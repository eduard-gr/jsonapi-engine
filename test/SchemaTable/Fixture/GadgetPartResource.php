<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\SchemaTable\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Деталь устройства над таблицей со схемой.
 */
#[ResourceAttribute('id', column: GadgetPartsEntity::ID)]
#[ResourceAttribute('name', column: GadgetPartsEntity::NAME)]
final class GadgetPartResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'gadget-part';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return GadgetPartsEntity::class;
    }
}
