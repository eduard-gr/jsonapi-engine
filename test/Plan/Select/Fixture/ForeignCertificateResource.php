<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сертификат из таблицы примера со связями на чужие источники: `score` (1:1), `notes` (1:N) — и на таблицу
 * `domains` (1:N).
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID, filter: [Operator::Eq, Operator::Lte])]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
final class ForeignCertificateResource extends AbstractResource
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
            'score' => new OneToOne(
                resource: ForeignScoreResource::class,
                relation: [CertificatesEntity::ID, ForeignScoresSource::CERTIFICATE_ID],
            ),
            'notes' => new OneToMany(
                resource: ForeignNoteResource::class,
                relation: [CertificatesEntity::ID, ForeignNotesSource::CERTIFICATE_ID],
            ),
            'domains' => new OneToMany(
                resource: DomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
