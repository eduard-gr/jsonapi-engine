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
 * `tracking` над сущностью с условием `TrackingComponentEntity`: id — id профиля, `kind` — вид компонента, только чтение.
 */
#[ResourceAttribute('id', column: TrackingComponentEntity::USER_PROFILE_ID)]
#[ResourceAttribute('data', column: TrackingComponentEntity::DATA)]
#[ResourceAttribute('kind', column: TrackingComponentEntity::COMPONENT_ID, mode: self::READ)]
final class TrackingResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'tracking';
    }

    public static function getModel(): string
    {
        return TrackingComponentEntity::class;
    }
}
