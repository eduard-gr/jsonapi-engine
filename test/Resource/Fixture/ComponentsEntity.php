<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `components` для JsonAttributeTest: настройки компонента лежат в колонке `data` текстом JSON.
 */
final class ComponentsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::JSON, nullable: true)]
    public const string DATA = 'data';
}
