<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сертификат из таблицы примера с детьми, которые пишут себя сами: `notes` (1:N) — `SelfWritingNoteResource`.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
final class SelfNotedCertificateResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'certificate';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'notes' => new OneToMany(
                resource: SelfWritingNoteResource::class,
                relation: [CertificatesEntity::ID, WritableNotesSource::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
