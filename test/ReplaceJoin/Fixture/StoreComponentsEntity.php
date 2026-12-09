<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Настройка аккаунта: строки создаются и меняются, но не удаляются.
 */
final class StoreComponentsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['store_components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string DATA = 'data';
}
