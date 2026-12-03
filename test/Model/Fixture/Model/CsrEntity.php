<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Model;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * CSR сертификата в отдельной таблице: первичный ключ — ссылка на сертификат.
 */
final class CsrEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificates_csr'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING)]
    public const string CSR = 'csr';
}
