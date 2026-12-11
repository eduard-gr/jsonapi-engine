<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `detail`: таблица `certificate_details`, идентификатор — её первичный ключ `certificate_id`.
 *
 * Можно создавать (`InsertInterface`): пишет себя через помощник примеров `Example\Database\MainTableWriter`.
 */
#[ResourceAttribute('id', column: CertificateDetailsEntity::CERTIFICATE_ID)]
#[ResourceAttribute('buyer_email', column: CertificateDetailsEntity::BUYER_EMAIL)]
#[ResourceAttribute('recipient_name', column: CertificateDetailsEntity::RECIPIENT_NAME)]
#[ResourceAttribute('recipient_email', column: CertificateDetailsEntity::RECIPIENT_EMAIL)]
#[ResourceAttribute('greeting_text', column: CertificateDetailsEntity::GREETING_TEXT)]
#[ResourceAttribute('design_template_id', column: CertificateDetailsEntity::DESIGN_TEMPLATE_ID)]
final class DetailResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'detail';
    }

    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return CertificateDetailsEntity::class;
    }
}
