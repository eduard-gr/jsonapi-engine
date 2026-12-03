<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Группы — чужой источник в роли родителя таблицы: сертификаты ссылаются на группу колонкой `provider_id`.
 */
final class ForeignGroupsSource extends ForeignRowsSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[\Override]
    public static function getReadOrientation(): array
    {
        return [self::ID];
    }

    #[\Override]
    protected function getRows(): array
    {
        return [
            [self::ID => 1, self::NAME => 'one'],
            [self::ID => 3, self::NAME => 'three'],
            [self::ID => 4, self::NAME => 'four'],
        ];
    }
}
