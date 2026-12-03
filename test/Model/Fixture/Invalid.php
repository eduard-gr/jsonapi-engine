<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Invalid;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\InnerJoin;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Test\Model\Fixture\Model\CustomersEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Model\OrdersEntity;

/**
 * Сущности и модели с ошибками для тестов `DatabaseEntitySource::validate()` и `ModelTree`.
 * Подключаются через require_once: PSR-4 требует по классу на файл.
 */

final class ThingsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['things'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string THING_ID = 'thing_id';

    #[EntityAttribute(type: self::INT)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

final class DetailsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['details'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string DETAIL_ID = 'detail_id';

    #[EntityAttribute(type: self::INT)]
    public const string THING_ID = 'thing_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::STRING)]
    public const string NOTE = 'note';
}

final class NotesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['notes'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string NOTE_ID = 'note_id';

    #[EntityAttribute(type: self::STRING)]
    public const string TEXT = 'text';
}

/**
 * Модель с ошибками на каждом уровне дерева для тестов `ModelTree`.
 */
final class BadModel
{
    public static function getModel(): Join
    {
        return new LeftJoin(
            left: new LeftJoin(
                left: new LeftJoin(
                    left: new LeftJoin(ThingsEntity::class, DetailsEntity::class, ['thing_id', 'note']),
                    right: NotesEntity::class,
                    relation: ['missing', 'note_id'],
                ),
                right: \stdClass::class,
                relation: ['id', 'id'],
            ),
            right: new InnerJoin(OrdersEntity::class, CustomersEntity::class, ['customer_id', 'id']),
            relation: ['thing_id', 'customer_name'],
        );
    }
}

/**
 * Сущности с ошибками в константах для тестов DatabaseEntitySource::validate().
 */
final class NoPrimaryEntity extends DatabaseEntitySource
{
    public const array TABLE = [];

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}

/** Имя таблицы с пустой частью. */
final class EmptyTablePartEntity extends DatabaseEntitySource
{
    public const array TABLE = ['billing', ''];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';
}

/** Имя таблицы из четырёх частей: больше, чем база, схема и таблица. */
final class LongTableEntity extends DatabaseEntitySource
{
    public const array TABLE = ['server', 'database', 'billing', 'certificates'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';
}

/** Имя таблицы не списком, а картой. */
final class KeyedTableEntity extends DatabaseEntitySource
{
    public const array TABLE = ['schema' => 'billing', 'table' => 'certificates'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';
}

final class BadEntity extends DatabaseEntitySource
{
    public const array TABLE = ['bad'];

    public const string ID = 'id';
    public const string NAME = 'name';
    public const string OWNER_ID = 'owner_id';
    public const string PARENT_ID = 'parent_id';
    public const string STRAY = 'stray';
    public const string ORPHAN = 'orphan';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::NAME => ['colum' => 'title', 'type' => 'varchar', 'unique' => 'yes'],
        self::OWNER_ID => ['type' => self::STRING, 'constraint' => self::FOREIGN, 'references' => ThingsEntity::class],
        self::PARENT_ID => ['type' => self::INT, 'constraint' => self::FOREIGN, 'references' => \stdClass::class],
        self::STRAY => ['type' => self::INT, 'references' => ThingsEntity::class],
        'unnamed' => ['type' => self::INT],
    ];
}
