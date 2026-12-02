<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset;

use Ggs\JsonApiEngine\Example\DataSource\NumberValue;
use RuntimeException;

/**
 * Идентификатор объекта наблюдения (`asset_id`). Правило - только границы колонки `integer`.
 * Неизвестный идентификатор правилом не ловится: это ответ 404 того, кто ищет строку, а не
 * отказ 400 при создании значения.
 */
final readonly class AssetIdentifier implements NumberValue
{
    /** Колонка `integer`: верхняя граница типа */
    private const MAX = 2147483647;

    public function __construct(
        public int $value,
    ) {
        if ($value < 0 || $value > self::MAX) {
            throw new RuntimeException('Invalid identifier');
        }
    }
}
