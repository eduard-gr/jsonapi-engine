<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;
use RuntimeException;

/**
 * Название объекта наблюдения. Пробелы по краям отбрасываются; пустым значение быть не может:
 * поле без значения стирают, а не записывают пустым. Длина - не больше, чем вмещает колонка.
 */
final readonly class CaptionAttribute implements AssetAttribute, StringValue
{
    /** Колонка `character varying(30)`: предел в символах, не в байтах */
    private const MAX_LENGTH = 30;

    #[Column('caption')]
    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
            throw new RuntimeException('Invalid caption');
        }

        $this->value = $value;
    }
}
