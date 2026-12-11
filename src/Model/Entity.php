<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

use Attribute;

/**
 * Параметры сущности (`DatabaseEntitySource`) PHP-атрибутом над её классом — то, что относится ко всей таблице, а
 * не к отдельной колонке (колонки описывает `#[EntityAttribute]`):
 *
 *     #[Entity(lock: RowLock::None)]
 *     final class FuelSensorEntity extends DatabaseEntitySource
 *
 * Атрибут необязателен: сущность без него получает значения по умолчанию. Параметры добавляются сюда по мере
 * надобности; сейчас он один:
 *  - `lock` — блокирует ли движок строки таблицы, когда читает их перед записью: родителя вложенного маршрута и
 *    детей владельца при записи списка связи «один ко многим» (`RowLock`), см. `DatabaseEntitySource::getLock()`.
 *
 * Имя таблицы остаётся константой `TABLE` сущности. Только данные, ничего не проверяет; читает
 * `DatabaseEntitySource`. У чужого источника (`ForeignDataSource`) атрибут не объявляется — ошибка `validate()`.
 * PHP атрибуты классов не наследует: параметры берутся только у самого класса сущности.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Entity
{
    /**
     * @param RowLock $lock блокировать ли строки таблицы при чтении перед записью; по умолчанию блокируются
     */
    public function __construct(
        public RowLock $lock = RowLock::ForUpdate,
    ) {
    }
}
