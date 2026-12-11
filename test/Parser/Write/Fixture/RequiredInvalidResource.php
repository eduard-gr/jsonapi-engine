<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\ProvidersEntity;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибки описания `required` для RequiredTest — `AbstractResource::validate()` обязан назвать каждую:
 *  - `id` — обязательный первичный ключ;
 *  - `code` — обязательный атрибут без `WRITE`;
 *  - `status` — в маске бит `DELETE`;
 *  - `currency` — обязателен при изменении, а `UPDATE` ресурсу не разрешён;
 *  - `provider` — маска связи не число операций (отрицательная).
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID, required: self::INSERT)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE, mode: self::READ, required: self::INSERT)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, required: self::INSERT | self::DELETE)]
#[ResourceAttribute('currency', column: CertificatesEntity::CURRENCY, required: self::UPDATE)]
final class RequiredInvalidResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'broken';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'provider' => new ManyToOne(
                resource: ProviderResource::class,
                relation: [CertificatesEntity::PROVIDER_ID, ProvidersEntity::ID],
                required: -1,
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
