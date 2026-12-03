<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Model;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

final class OrdersEntity extends DatabaseEntitySource
{
    public const array TABLE = ['orders'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING, column: 'number')]
    public const string ORDER_NUMBER = 'order_number';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: CustomersEntity::class)]
    public const string CUSTOMER_ID = 'customer_id';
}
