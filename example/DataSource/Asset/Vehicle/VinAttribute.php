<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;
use RuntimeException;

/**
 * Идентификационный номер машины (VIN). Пробелы по краям отбрасываются; пустым значение быть не
 * может: поле без значения стирают, а не записывают пустым. Длина - не больше, чем вмещает
 * колонка.
 */
final readonly class VinAttribute implements VehicleAttribute, StringValue
{
    /** Колонка `character varying(20)`: предел в символах, не в байтах */
    private const MAX_LENGTH = 20;

    #[Column('vin')]
    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
            throw new RuntimeException('Invalid VIN');
        }

        $this->value = $value;
    }
}
