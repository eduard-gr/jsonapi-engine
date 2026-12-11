<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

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
 * `map` над сущностью с условием `MapComponentEntity`: id — id профиля, `kind` — вид компонента, только чтение.
 */
#[ResourceAttribute('id', column: MapComponentEntity::USER_PROFILE_ID)]
#[ResourceAttribute('data', column: MapComponentEntity::DATA)]
#[ResourceAttribute('kind', column: MapComponentEntity::COMPONENT_ID, mode: self::READ)]
final class MapResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'map';
    }

    public static function getModel(): string
    {
        return MapComponentEntity::class;
    }
}
