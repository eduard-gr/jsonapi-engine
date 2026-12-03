<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `domains`: домены сертификата, 1:N от `certificates`.
 */
final class DomainsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['domains'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: CertificatesEntity::class)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING, unique: true)]
    public const string DOMAIN_NAME = 'domain_name';

    #[EntityAttribute(type: self::BOOL)]
    public const string IS_PRIMARY = 'is_primary';

    #[EntityAttribute(type: self::DATETIME)]
    public const string CREATED_AT = 'created_at';
}
