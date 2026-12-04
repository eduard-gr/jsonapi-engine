<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для ResourceDeserializerTest: сертификат, у которого клиент пишет дату и время. `created_at` — `datetime`
 * по колонке, `issued_on` — та же колонка с типом `date` у атрибута. Строку строит движок — он и проверяет формат.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('created_at', column: CertificatesEntity::CREATED_AT, nullable: true)]
#[ResourceAttribute('issued_on', column: CertificatesEntity::CREATED_AT, type: self::DATE)]
final class DatedCertificateResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'dated-certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
