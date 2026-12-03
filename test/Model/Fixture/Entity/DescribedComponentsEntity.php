<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Сущность, описанная PHP-атрибутами над константами колонок (без `COLUMNS`): все параметры `EntityAttribute`.
 */
final class DescribedComponentsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: CertificatesEntity::class)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::INT, column: 'pbcom_id', mode: self::READ | self::FIXED, value: 70)]
    public const string KIND = 'kind';

    #[EntityAttribute(type: self::STRING, unique: true)]
    public const string CODE = 'code';

    #[EntityAttribute(type: self::STRING, nullable: true, class: \stdClass::class)]
    public const string NOTE = 'note';
}
