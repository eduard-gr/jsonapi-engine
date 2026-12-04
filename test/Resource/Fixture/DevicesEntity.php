<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `devices` для WriteOnlyAttributeTest: устройство с логином и паролем доступа.
 */
final class DevicesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['devices'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string USERNAME = 'username';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string PASSWORD = 'password';
}
