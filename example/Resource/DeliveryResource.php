<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Entity\CertificateDeliveryMetaEntity;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `delivery`: таблица `certificate_delivery_meta`, идентификатор — её первичный ключ `certificate_id`.
 *
 * Можно создавать (`getMethods()`: `INSERT`): вставку см. `Executor\Insert\InsertResourceWriter`; изменять и удалять
 * (`UPDATE`, `DELETE`).
 */
#[ResourceAttribute('id', column: CertificateDeliveryMetaEntity::CERTIFICATE_ID)]
#[ResourceAttribute('delivery_channel', column: CertificateDeliveryMetaEntity::DELIVERY_CHANNEL)]
#[ResourceAttribute('is_sent', column: CertificateDeliveryMetaEntity::IS_SENT, filter: [Operator::Eq])]
#[ResourceAttribute('external_provider_id', column: CertificateDeliveryMetaEntity::EXTERNAL_PROVIDER_ID)]
final class DeliveryResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'delivery';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return CertificateDeliveryMetaEntity::class;
    }
}
