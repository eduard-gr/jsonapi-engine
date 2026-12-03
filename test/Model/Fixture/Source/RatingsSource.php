<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Source;

use Ggs\JsonApiEngine\Model\DataSource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\ForeignDataSource;

/**
 * Чужой источник: наследник `DataSource`, но не `DatabaseEntitySource` — только описание колонок.
 */
final class RatingsSource extends ForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::INT)]
    public const string SCORE = 'score';
}
