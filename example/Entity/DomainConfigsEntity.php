<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `domain_configs`: настройки домена, 1:1 с `domains`.
 *
 * `domain_id` — первичный ключ и одновременно внешний ключ на `domains.id`. Колонка описывает только одно
 * ограничение, поэтому записано `PRIMARY`; связь с доменом задаётся в модели ресурса.
 */
final class DomainConfigsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['domain_configs'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string DOMAIN_ID = 'domain_id';

    #[EntityAttribute(type: self::BOOL)]
    public const string AUTO_RENEW = 'auto_renew';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string DNS_PROVIDER = 'dns_provider';

    #[EntityAttribute(type: self::BOOL, nullable: true)]
    public const string SSL_REDIRECT_ENABLED = 'ssl_redirect_enabled';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string CUSTOM_NGINX_CONFIG = 'custom_nginx_config';
}
