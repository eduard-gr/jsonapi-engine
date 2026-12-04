<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибки описания с типом `json` для JsonAttributeTest: значение JSON не сравнить и не упорядочить. Несколько классов
 * в одном файле — подключается через `require_once`.
 */
abstract class JsonInvalidResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'component';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return ComponentsEntity::class;
    }
}

#[ResourceAttribute('id', column: ComponentsEntity::ID)]
#[ResourceAttribute('settings', column: ComponentsEntity::DATA, filter: [Operator::Eq])]
final class JsonFilteredResource extends JsonInvalidResource
{
}

#[ResourceAttribute('id', column: ComponentsEntity::ID)]
#[ResourceAttribute('settings', column: ComponentsEntity::DATA, sort: true)]
final class JsonSortedResource extends JsonInvalidResource
{
}

final class JsonUniqueEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::JSON, unique: true)]
    public const string DATA = 'data';
}

final class JsonFixedEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::JSON, mode: self::READ | self::FIXED, value: '{}')]
    public const string DATA = 'data';
}
