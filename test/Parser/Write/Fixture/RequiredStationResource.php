<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Example\Entity\ProvidersEntity;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс с обязательными атрибутами и связями для RequiredTest (таблица `certificates` примера):
 *  - `code` — обязателен при вставке;
 *  - `status` — обязателен и при вставке, и при изменении;
 *  - `currency` — обязателен при вставке и `nullable`: при вставке нужно значение, обнулить можно потом;
 *  - `nominal` — необязательный;
 *  - `provider` (внешний ключ) и `pumps` (по владению) — обязательны при вставке.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE, required: self::INSERT)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, required: self::INSERT | self::UPDATE)]
#[ResourceAttribute('currency', column: CertificatesEntity::CURRENCY, nullable: true, required: self::INSERT)]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL)]
final class RequiredStationResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'station';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'provider' => new ManyToOne(
                resource: ProviderResource::class,
                relation: [CertificatesEntity::PROVIDER_ID, ProvidersEntity::ID],
                required: self::INSERT,
            ),
            'pumps' => new OneToMany(
                resource: RequiredPumpResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
                required: self::INSERT,
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
