<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

final class CertificatesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificates'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string DOMAIN_NAME = 'domain_name';

    #[EntityAttribute(type: self::STRING)]
    public const string STATUS = 'status';

    #[EntityAttribute(type: self::DATE, nullable: true)]
    public const string EXPIRES_AT = 'expires_at';

    #[EntityAttribute(type: self::DATETIME)]
    public const string DATE_CREATED = 'date_created';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: ProvidersEntity::class, nullable: true)]
    public const string PROVIDER_ID = 'provider_id';

    #[EntityAttribute(type: self::INT)]
    public const string USER_ID = 'user_id';
}
