<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\SchemaTable\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Устройство над таблицей со схемой; детали — связь по владению.
 */
#[ResourceAttribute('id', column: GadgetsEntity::ID)]
#[ResourceAttribute('title', column: GadgetsEntity::TITLE)]
final class GadgetResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'gadget';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'parts' => new OneToMany(
                resource: GadgetPartResource::class,
                relation: [GadgetsEntity::ID, GadgetPartsEntity::GADGET_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return GadgetsEntity::class;
    }
}
