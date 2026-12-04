<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `vehicles` для ValueClassTest: у колонок объявлены классы значений; широта и долгота делят один класс.
 */
final class VehiclesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['vehicles'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::STRING, class: VinAttribute::class)]
    public const string VIN = 'vin';

    #[EntityAttribute(type: self::STRING, class: DistanceUnit::class)]
    public const string DISTANCE_UNIT = 'distance_unit';

    #[EntityAttribute(type: self::DATE, nullable: true, class: LicenseEndAttribute::class)]
    public const string LICENSE_END = 'license_end';

    #[EntityAttribute(type: self::FLOAT, nullable: true, class: LocationAttribute::class)]
    public const string LATITUDE = 'latitude';

    #[EntityAttribute(type: self::FLOAT, nullable: true, class: LocationAttribute::class)]
    public const string LONGITUDE = 'longitude';
}
