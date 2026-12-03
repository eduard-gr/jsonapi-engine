<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

use Attribute;

/**
 * Колонка таблицы, в которой хранится значение. Ставится на свойство объекта поля; у enum,
 * где свойство `value` встроенное, - на сам enum. Составной объект поля помечает каждое
 * свойство своей колонкой.
 *
 * Это осознанный компромисс: объект поля знает имя своей колонки, зато репозиторию нечего
 * перечислять и поле нельзя забыть сопоставить.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS)]
final readonly class Column
{
    public function __construct(
        public string $name,
    ) {
    }
}
