<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;
use RuntimeException;

/**
 * Цвет линии на карте. Обязателен: пустым быть не может. Колонка `character varying` без длины,
 * поэтому предела длины нет.
 */
final readonly class LineColorAttribute implements VehicleAttribute, StringValue
{
    #[Column('line_color')]
    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '') {
            throw new RuntimeException('Invalid line color');
        }

        $this->value = $value;
    }
}
