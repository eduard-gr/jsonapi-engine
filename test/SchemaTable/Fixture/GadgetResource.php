<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\SchemaTable\Fixture;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Устройство над таблицей со схемой; детали — связь по владению.
 */
#[ResourceAttribute('id', column: GadgetsEntity::ID)]
#[ResourceAttribute('title', column: GadgetsEntity::TITLE)]
final class GadgetResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'gadget';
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
