<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ребёнок `RequiredStationResource` для RequiredTest (таблица `domains` примера): `name` обязателен при вставке —
 * правило действует и для ресурса из `included`.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('name', column: DomainsEntity::DOMAIN_NAME, required: self::INSERT)]
final class RequiredPumpResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'pump';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }
}
