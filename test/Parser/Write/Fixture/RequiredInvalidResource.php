<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\ProvidersEntity;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\ManyToOne;

/**
 * Ошибки описания `required` для RequiredTest — `Resource::validate()` обязан назвать каждую:
 *  - `id` — обязательный первичный ключ;
 *  - `code` — обязательный атрибут без `WRITE`;
 *  - `status` — в маске бит `DELETE`;
 *  - `currency` — обязателен при изменении, а `UPDATE` ресурсу не разрешён;
 *  - `provider` — маска связи не число операций (отрицательная).
 */
final class RequiredInvalidResource extends Resource
{
    public const string TYPE = 'broken';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string CODE = 'code';
    public const string STATUS = 'status';
    public const string CURRENCY = 'currency';
    public const string PROVIDER = 'provider';

    public const array ATTRIBUTES = [
        self::ID => [
            'column' => CertificatesEntity::ID,
            'type' => self::INT,
            'constraint' => self::PRIMARY,
            'required' => self::INSERT,
        ],
        self::CODE => [
            'column' => CertificatesEntity::CODE,
            'type' => self::STRING,
            'mode' => self::READ,
            'required' => self::INSERT,
        ],
        self::STATUS => [
            'column' => CertificatesEntity::STATUS,
            'type' => self::STRING,
            'required' => self::INSERT | self::DELETE,
        ],
        self::CURRENCY => ['column' => CertificatesEntity::CURRENCY, 'type' => self::STRING, 'required' => self::UPDATE],
    ];

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            self::PROVIDER => new ManyToOne(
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
