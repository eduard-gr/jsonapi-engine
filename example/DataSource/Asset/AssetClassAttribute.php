<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;

/**
 * Вид объекта наблюдения: значения типа базы данных. `asset` - полиморфная таблица: вид
 * говорит, какая дочерняя таблица продолжает строку (`vehicle`, `fuel_station`).
 */
#[Column('class')]
enum AssetClassAttribute: string implements AssetAttribute, StringValue
{
    case Vehicle = 'VEHICLE';
    case FuelStation = 'FUEL_STATION';
}
