<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `certificate` из двух таблиц: `LeftJoin(certificates, certificate_details, [id, certificate_id])`; атрибуты деталей
 * (`buyer_email`, …) — атрибуты сертификата, а не отдельный ресурс `detail`. Связи — как у `CertificateResource`,
 * без `detail` (детали внутри модели).
 *
 * Пример ресурса из нескольких таблиц для вставки (`example/insert-plan.php`, `example/insert-document.php`): модель
 * разворачивается в `InsertEntityJoinWriter(parent: certificates, child: InsertOptionalEntityWriter(certificate_details))`
 * (планировщиком или руками), строка деталей не вставляется, если ни одной её колонки не прислали. В деревьях
 * SELECT примера не используется.
 *
 * Можно создавать, изменять и удалять (`getMethods()`: `INSERT`, `UPDATE`, `DELETE`): сценарии записи —
 * example/patch-document.php.
 *
 * Атрибуты сертификата перечислены здесь заново (те же, что у `CertificateResource`): строки `#[ResourceAttribute]`
 * другого класса сюда не подставить.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL)]
#[ResourceAttribute('currency', column: CertificatesEntity::CURRENCY)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq, Operator::Ne])]
#[ResourceAttribute('created_at', column: CertificatesEntity::CREATED_AT, filter: [Operator::Gte, Operator::Lt])]
// детали сертификата
#[ResourceAttribute('buyer_email', column: CertificateDetailsEntity::BUYER_EMAIL)]
#[ResourceAttribute('recipient_name', column: CertificateDetailsEntity::RECIPIENT_NAME)]
#[ResourceAttribute('recipient_email', column: CertificateDetailsEntity::RECIPIENT_EMAIL)]
#[ResourceAttribute('greeting_text', column: CertificateDetailsEntity::GREETING_TEXT)]
#[ResourceAttribute('design_template_id', column: CertificateDetailsEntity::DESIGN_TEMPLATE_ID)]
final class CertificateWithDetailResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return CertificateResource::getType();
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        $relationships = CertificateResource::getRelationships();
        unset($relationships['detail']);

        return $relationships;
    }

    public static function getModel(): LeftJoin
    {
        return new LeftJoin(
            left: CertificatesEntity::class,
            right: CertificateDetailsEntity::class,
            relation: [CertificatesEntity::ID, CertificateDetailsEntity::CERTIFICATE_ID],
        );
    }
}
