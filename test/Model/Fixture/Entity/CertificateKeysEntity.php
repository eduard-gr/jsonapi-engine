<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

final class CertificateKeysEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificate_keys'];

    #[EntityAttribute(type: self::INT, column: 'id', constraint: self::PRIMARY)]
    public const string KEY_ID = 'key_id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: CertificatesEntity::class, unique: true)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING, column: 'algorithm')]
    public const string KEY_ALGORITHM = 'key_algorithm';

    #[EntityAttribute(type: self::INT, column: 'size')]
    public const string KEY_SIZE = 'key_size';
}
