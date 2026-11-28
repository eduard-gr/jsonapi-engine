<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\OneToMany;

/**
 * Сертификат из таблицы примера с детьми в таблице, которые удаляют себя сами: `domains` (1:N) —
 * `SelfDeletingDomainResource`.
 */
final class SelfDomainedCertificateResource extends Resource
{
    public const string TYPE = 'certificate';

    public const int METHODS = self::UPDATE;

    public const string ID = 'id';
    public const string CODE = 'code';
    public const string DOMAINS = 'domains';

    public const array ATTRIBUTES = [
        self::ID => ['column' => CertificatesEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::CODE => ['column' => CertificatesEntity::CODE, 'type' => self::STRING],
    ];

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            self::DOMAINS => new OneToMany(
                resource: SelfDeletingDomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
