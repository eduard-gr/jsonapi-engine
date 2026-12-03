<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `providers`: справочник провайдеров, у сертификата один провайдер (N:1 от `certificates`).
 */
final class ProvidersEntity extends DatabaseEntitySource
{
    public const array TABLE = ['providers'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING, unique: true)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string WEBSITE = 'website';

    #[EntityAttribute(type: self::DATETIME)]
    public const string CREATED_AT = 'created_at';
}
