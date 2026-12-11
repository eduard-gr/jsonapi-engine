<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificateDeliveryMetaEntity;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `delivery`: таблица `certificate_delivery_meta`, идентификатор — её первичный ключ `certificate_id`.
 *
 * Можно создавать, изменять и удалять (`InsertInterface`, `UpdateInterface`, `DeleteInterface`): пишет себя через помощник примеров `Example\Database\MainTableWriter`.
 */
#[ResourceAttribute('id', column: CertificateDeliveryMetaEntity::CERTIFICATE_ID)]
#[ResourceAttribute('delivery_channel', column: CertificateDeliveryMetaEntity::DELIVERY_CHANNEL)]
#[ResourceAttribute('is_sent', column: CertificateDeliveryMetaEntity::IS_SENT, filter: [Operator::Eq])]
#[ResourceAttribute('external_provider_id', column: CertificateDeliveryMetaEntity::EXTERNAL_PROVIDER_ID)]
final class DeliveryResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'delivery';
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
