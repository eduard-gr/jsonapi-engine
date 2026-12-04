<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Класс значения над колонкой `date`: в конструктор приходит уже разобранная дата.
 */
final readonly class LicenseEndAttribute
{
    public function __construct(
        public DateTimeImmutable $value,
    ) {
        if ((int) $value->format('Y') < 1950) {
            throw new InvalidArgumentException('Invalid license expiry date');
        }
    }
}
