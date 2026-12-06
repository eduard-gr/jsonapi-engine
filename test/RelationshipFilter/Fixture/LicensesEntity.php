<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Права водителя: строка есть не у каждого водителя (`driver_id` уникален).
 */
final class LicensesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['licenses'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string DRIVER_ID = 'driver_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NUMBER = 'number';
}
