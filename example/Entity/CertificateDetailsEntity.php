<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `certificate_details`: детали сертификата, 1:1 с `certificates`.
 *
 * `certificate_id` — первичный ключ и одновременно внешний ключ на `certificates.id`. Колонка описывает только одно
 * ограничение, поэтому записано `PRIMARY`; связь с сертификатом задаётся в модели ресурса.
 */
final class CertificateDetailsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificate_details'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING)]
    public const string BUYER_EMAIL = 'buyer_email';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string RECIPIENT_NAME = 'recipient_name';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string RECIPIENT_EMAIL = 'recipient_email';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string GREETING_TEXT = 'greeting_text';

    #[EntityAttribute(type: self::INT, nullable: true)]
    public const string DESIGN_TEMPLATE_ID = 'design_template_id';
}
