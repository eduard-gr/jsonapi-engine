<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Model;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Ключ сертификата с алгоритмом из справочника `key_algorithms`.
 */
final class KeysEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificate_keys'];

    #[EntityAttribute(type: self::INT, column: 'id', constraint: self::PRIMARY)]
    public const string KEY_ID = 'key_id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::INT, column: 'size')]
    public const string KEY_SIZE = 'key_size';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: KeyAlgorithmsEntity::class)]
    public const string ALGORITHM_ID = 'algorithm_id';
}
