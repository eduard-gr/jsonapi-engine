<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `domain_logs`: логи домена, 1:N от `domains` (у домена может не быть ни одного).
 */
final class DomainLogsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['domain_logs'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: DomainsEntity::class)]
    public const string DOMAIN_ID = 'domain_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOG_LEVEL = 'log_level';

    #[EntityAttribute(type: self::STRING)]
    public const string MESSAGE = 'message';

    #[EntityAttribute(type: self::DATETIME)]
    public const string CREATED_AT = 'created_at';
}
