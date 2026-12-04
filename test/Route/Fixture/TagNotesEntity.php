<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `tag_notes` для RouteTest.
 */
final class TagNotesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['tag_notes'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: AssetTagsEntity::class)]
    public const string ASSET_TAG_ID = 'asset_tag_id';

    #[EntityAttribute(type: self::STRING)]
    public const string TEXT = 'text';
}
