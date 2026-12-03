<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сертификат из таблицы примера — родитель вложенного маршрута `/certificates/{id}/domains…` к
 * `SelfWritingDomainResource`.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
final class SelfRoutedCertificateResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'domains' => new OneToMany(
                resource: SelfWritingDomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
