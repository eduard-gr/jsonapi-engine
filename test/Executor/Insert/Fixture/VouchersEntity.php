<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Insert\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `vouchers` для OptionalParentTest: `vendor_id` ссылается на `vendors` и может быть NULL (ваучер без продавца).
 */
final class VouchersEntity extends DatabaseEntitySource
{
    public const array TABLE = ['vouchers'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: VendorsEntity::class, nullable: true)]
    public const string VENDOR_ID = 'vendor_id';

    #[EntityAttribute(type: self::STRING)]
    public const string CODE = 'code';
}
