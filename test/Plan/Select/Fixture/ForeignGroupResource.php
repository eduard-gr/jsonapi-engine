<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `group` над чужим источником `ForeignGroupsSource` — родитель сертификатов из таблицы.
 */
#[ResourceAttribute('id', column: ForeignGroupsSource::ID)]
#[ResourceAttribute('name', column: ForeignGroupsSource::NAME)]
final class ForeignGroupResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'group';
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
            'certificates' => new OneToMany(
                resource: ForeignCertificateResource::class,
                relation: [ForeignGroupsSource::ID, CertificatesEntity::PROVIDER_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return ForeignGroupsSource::class;
    }
}
