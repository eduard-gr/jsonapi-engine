<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

/**
 * Класс значения — перечисление: единица расстояния.
 */
enum DistanceUnit: string
{
    case Kilometer = 'km';
    case Mile = 'mi';
}
