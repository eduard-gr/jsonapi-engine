<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Document\ResourceRecord;

/**
 * Ошибки описания класса значения для ValueClassTest. Несколько классов в одном файле — подключается через
 * `require_once`.
 */
enum PlainUnit
{
    case Kilometer;
}

final class MismatchedEntity extends DatabaseEntitySource
{
    public const array TABLE = ['vehicles'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    // перечисление без значений
    #[EntityAttribute(type: self::STRING, class: PlainUnit::class)]
    public const string DISTANCE_UNIT = 'distance_unit';

    // класс над строкой — у числовой колонки
    #[EntityAttribute(type: self::INT, class: VinAttribute::class)]
    public const string VIN = 'vin';

    // класс двух колонок — у одной
    #[EntityAttribute(type: self::FLOAT, class: LocationAttribute::class)]
    public const string ALTITUDE = 'altitude';

    // у колонок одного атрибута разные классы
    #[EntityAttribute(type: self::FLOAT, class: LocationAttribute::class)]
    public const string LATITUDE = 'latitude';

    #[EntityAttribute(type: self::FLOAT)]
    public const string LONGITUDE = 'longitude';
}

#[ResourceAttribute('id', column: MismatchedEntity::ID)]
#[ResourceAttribute('distance_unit', column: MismatchedEntity::DISTANCE_UNIT)]
#[ResourceAttribute('vin', column: MismatchedEntity::VIN)]
#[ResourceAttribute('altitude', column: MismatchedEntity::ALTITUDE)]
#[ResourceAttribute('location', column: [MismatchedEntity::LATITUDE, MismatchedEntity::LONGITUDE], mode: self::READ)]
final class MismatchedResource extends AbstractResource implements SerializeInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'mismatched';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return MismatchedEntity::class;
    }

    #[\Override]
    public function serialize(array $tuple, array $fields): ResourceRecord
    {
        return new ResourceRecord(
            id: (int) $tuple[MismatchedEntity::ID],
            type: self::getType(),
            attributes: [],
            relationships: [],
        );
    }
}
