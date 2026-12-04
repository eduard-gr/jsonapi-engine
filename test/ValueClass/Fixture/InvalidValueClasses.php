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

    #[EntityAttribute(type: self::STRING)]
    public const string DISTANCE_UNIT = 'distance_unit';

    #[EntityAttribute(type: self::INT)]
    public const string VIN = 'vin';

    #[EntityAttribute(type: self::FLOAT)]
    public const string ALTITUDE = 'altitude';

    #[EntityAttribute(type: self::FLOAT)]
    public const string LATITUDE = 'latitude';

    #[EntityAttribute(type: self::FLOAT)]
    public const string LONGITUDE = 'longitude';
}

#[ResourceAttribute('id', column: MismatchedEntity::ID)]
// перечисление без значений
#[ResourceAttribute('distance_unit', column: MismatchedEntity::DISTANCE_UNIT, class: PlainUnit::class)]
// класс над строкой — у числового атрибута
#[ResourceAttribute('vin', column: MismatchedEntity::VIN, class: VinAttribute::class)]
// класс двух колонок — у одной
#[ResourceAttribute('altitude', column: MismatchedEntity::ALTITUDE, class: LocationAttribute::class)]
// класса нет
#[ResourceAttribute('latitude', column: MismatchedEntity::LATITUDE, class: 'Missing\\LatitudeAttribute')]
// объект строится только из присланного, а атрибут только читается
#[ResourceAttribute('location', column: [MismatchedEntity::LATITUDE, MismatchedEntity::LONGITUDE], mode: self::READ, class: LocationAttribute::class)]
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
