<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Insert\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `vendors` для OptionalParentTest: родитель `vouchers` (на неё ссылается `vouchers.vendor_id`).
 */
final class VendorsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['vendors'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string TITLE = 'title';
}
