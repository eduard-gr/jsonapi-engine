<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\OneToMany;

/**
 * Сертификат из таблицы примера — родитель вложенного маршрута `/certificates/{id}/domains…` к
 * `SelfWritingDomainResource`.
 */
final class SelfRoutedCertificateResource extends Resource
{
    public const string TYPE = 'certificate';

    public const string ID = 'id';
    public const string DOMAINS = 'domains';

    public const array ATTRIBUTES = [
        self::ID => ['column' => CertificatesEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
    ];

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            self::DOMAINS => new OneToMany(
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
