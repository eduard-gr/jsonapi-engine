<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ребёнок `RequiredStationResource` для RequiredTest (таблица `domains` примера): `name` обязателен при вставке —
 * правило действует и для ресурса из `included`.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('name', column: DomainsEntity::DOMAIN_NAME, required: self::INSERT)]
final class RequiredPumpResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'pump';
    }

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }
}
