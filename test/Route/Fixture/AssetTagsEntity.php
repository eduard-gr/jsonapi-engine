<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `asset_tags` для RouteTest.
 */
final class AssetTagsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['asset_tags'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: AssetsEntity::class)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::STRING)]
    public const string TAG = 'tag';
}
