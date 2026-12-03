<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `certificates`: главная таблица.
 *
 * `nominal` — `DECIMAL(10, 2)`: в словаре типов нет десятичного, а `FLOAT` терял бы точность денежной суммы,
 * поэтому `STRING` — точное значение строкой, как pg-wrapper отдаёт `numeric`.
 */
final class CertificatesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificates'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: ProvidersEntity::class)]
    public const string PROVIDER_ID = 'provider_id';

    #[EntityAttribute(type: self::STRING, unique: true)]
    public const string CODE = 'code';

    #[EntityAttribute(type: self::STRING)]
    public const string NOMINAL = 'nominal';

    #[EntityAttribute(type: self::STRING)]
    public const string CURRENCY = 'currency';

    #[EntityAttribute(type: self::STRING)]
    public const string STATUS = 'status';

    #[EntityAttribute(type: self::DATETIME)]
    public const string CREATED_AT = 'created_at';
}
