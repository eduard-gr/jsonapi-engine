<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;

/** Вид транспортного средства: значения типа базы данных. */
#[Column('type')]
enum VehicleTypeAttribute: string implements VehicleAttribute, StringValue
{
    case Cars = 'CARS';
    case Truck = 'TRUCK';
    case Bus = 'BUS';
    case Tractor = 'TRACTOR';
}
