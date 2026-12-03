<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;
use RuntimeException;

/**
 * Адрес станции. Обязателен: пустым быть не может. Пробелы по краям отбрасываются; длина - не
 * больше, чем вмещает колонка.
 */
final readonly class AddressAttribute implements FuelStationAttribute, StringValue
{
    /** Колонка `character varying(100)`: предел в символах, не в байтах */
    private const MAX_LENGTH = 100;

    #[Column('address')]
    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
            throw new RuntimeException('Invalid address');
        }

        $this->value = $value;
    }
}
