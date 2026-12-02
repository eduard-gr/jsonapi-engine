<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Insert\Fixture;

use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для OptionalParentTest, где необязательная сторона модели — родитель: `LeftJoin(vouchers, vendors,
 * [vendor_id, id])`. `vouchers.vendor_id` ссылается на `vendors`, поэтому `vendors` (правая сторона `LeftJoin`,
 * обёрнута в `InsertOptionalEntityNode`) вставляется первой, а её ключ уходит ваучеру колонкой связи. Без атрибутов
 * продавца `vendors` пропускается, и `vendor_id` остаётся NULL.
 */
#[ResourceAttribute('id', column: VouchersEntity::ID)]
#[ResourceAttribute('code', column: VouchersEntity::CODE)]
#[ResourceAttribute('vendor_title', column: VendorsEntity::TITLE, nullable: true)]
final class VoucherWithVendorResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'voucher';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): LeftJoin
    {
        return new LeftJoin(
            left: VouchersEntity::class,
            right: VendorsEntity::class,
            relation: [VouchersEntity::VENDOR_ID, VendorsEntity::ID],
        );
    }
}
