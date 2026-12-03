<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `certificate_delivery_meta`: доставка сертификата, 1:1 с `certificate_details` (может отсутствовать).
 *
 * `certificate_id` — первичный ключ и одновременно внешний ключ на `certificate_details.certificate_id`. Колонка
 * описывает только одно ограничение, поэтому записано `PRIMARY`; связь задаётся в модели ресурса.
 */
final class CertificateDeliveryMetaEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificate_delivery_meta'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING)]
    public const string DELIVERY_CHANNEL = 'delivery_channel';

    #[EntityAttribute(type: self::BOOL)]
    public const string IS_SENT = 'is_sent';

    #[EntityAttribute(type: self::DATETIME, nullable: true)]
    public const string SENT_AT = 'sent_at';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string EXTERNAL_PROVIDER_ID = 'external_provider_id';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string DELIVERY_ERROR_LOG = 'delivery_error_log';
}
