<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Model;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

final class KeyAlgorithmsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['key_algorithms'];

    #[EntityAttribute(type: self::INT, column: 'id', constraint: self::PRIMARY)]
    public const string KEY_ALGORITHM_ID = 'key_algorithm_id';

    #[EntityAttribute(type: self::STRING, column: 'name')]
    public const string KEY_ALGORITHM = 'key_algorithm';
}
