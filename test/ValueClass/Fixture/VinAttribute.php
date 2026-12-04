<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use RuntimeException;

/**
 * Класс значения над одной колонкой: VIN — 17 символов. Правило — в конструкторе.
 */
final readonly class VinAttribute
{
    public function __construct(
        public string $value,
    ) {
        if (\strlen($value) !== 17) {
            throw new RuntimeException('VIN must be 17 characters');
        }
    }
}
