<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

final class ProvidersEntity extends DatabaseEntitySource
{
    public const array TABLE = ['providers'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::STRING)]
    public const string API_URL = 'api_url';
}
