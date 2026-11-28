<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Example\Entity\ProvidersEntity;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;

/**
 * Ресурс с обязательными атрибутами и связями для RequiredTest (таблица `certificates` примера):
 *  - `code` — обязателен при вставке;
 *  - `status` — обязателен и при вставке, и при изменении;
 *  - `currency` — обязателен при вставке и `nullable`: при вставке нужно значение, обнулить можно потом;
 *  - `nominal` — необязательный;
 *  - `provider` (внешний ключ) и `pumps` (по владению) — обязательны при вставке.
 */
final class RequiredStationResource extends Resource
{
    public const string TYPE = 'station';

    public const int METHODS = self::INSERT | self::UPDATE;

    public const string ID = 'id';
    public const string CODE = 'code';
    public const string STATUS = 'status';
    public const string CURRENCY = 'currency';
    public const string NOMINAL = 'nominal';
    public const string PROVIDER = 'provider';
    public const string PUMPS = 'pumps';

    public const array ATTRIBUTES = [
        self::ID => ['column' => CertificatesEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::CODE => ['column' => CertificatesEntity::CODE, 'type' => self::STRING, 'required' => self::INSERT],
        self::STATUS => [
            'column' => CertificatesEntity::STATUS,
            'type' => self::STRING,
            'required' => self::INSERT | self::UPDATE,
        ],
        self::CURRENCY => [
            'column' => CertificatesEntity::CURRENCY,
            'type' => self::STRING,
            'nullable' => true,
            'required' => self::INSERT,
        ],
        self::NOMINAL => ['column' => CertificatesEntity::NOMINAL, 'type' => self::STRING],
    ];

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            self::PROVIDER => new ManyToOne(
                resource: ProviderResource::class,
                relation: [CertificatesEntity::PROVIDER_ID, ProvidersEntity::ID],
                required: self::INSERT,
            ),
            self::PUMPS => new OneToMany(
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
