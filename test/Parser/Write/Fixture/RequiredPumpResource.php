<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Resource;

/**
 * Ребёнок `RequiredStationResource` для RequiredTest (таблица `domains` примера): `name` обязателен при вставке —
 * правило действует и для ресурса из `included`.
 */
final class RequiredPumpResource extends Resource
{
    public const string TYPE = 'pump';

    public const int METHODS = self::INSERT | self::UPDATE | self::DELETE;

    public const string ID = 'id';
    public const string NAME = 'name';

    public const array ATTRIBUTES = [
        self::ID => ['column' => DomainsEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::NAME => ['column' => DomainsEntity::DOMAIN_NAME, 'type' => self::STRING, 'required' => self::INSERT],
    ];

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }
}
