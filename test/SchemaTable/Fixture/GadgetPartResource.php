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
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Деталь устройства над таблицей со схемой.
 */
#[ResourceAttribute('id', column: GadgetPartsEntity::ID)]
#[ResourceAttribute('name', column: GadgetPartsEntity::NAME)]
final class GadgetPartResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'gadget-part';
    }

    public static function getModel(): string
    {
        return GadgetPartsEntity::class;
    }
}
