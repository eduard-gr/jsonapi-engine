<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Model;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Сертификаты со ссылкой на заказ.
 */
final class OrderedCertificatesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificates'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string STATUS = 'status';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: OrdersEntity::class)]
    public const string ORDER_ID = 'order_id';
}
