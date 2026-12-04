<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

use Attribute;

/**
 * Описание одной колонки источника (`DataSource`: сущности или чужого источника) PHP-атрибутом над константой
 * колонки:
 *
 *     #[EntityAttribute(type: self::STRING, nullable: true)]
 *     public const string VIN = 'vin';
 *
 * Колонка объявлена один раз: константа — её имя (на неё ссылаются ресурсы и модели), атрибут над ней — её
 * описание. `column` и `value` допустимы только у `DatabaseEntitySource`. Пишется одной строкой. Читает
 * `DataSource::getColumns()`: атрибуты констант класса в порядке объявления, каждое описание — массивом
 * (`getDescription()`), с которым работает движок. Вторая запись тех же описаний — константа `COLUMNS` (массив
 * `имя => описание` с ключами, равными параметрам); в одном классе они не смешиваются. Только данные, ничего не
 * проверяет: проверки — в `DataSource::validate()`.
 */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final readonly class EntityAttribute
{
    /**
     * @param string            $type       тип значения (`MetadataInterface::INT`, `STRING`…)
     * @param string|null       $column     имя колонки в таблице, если оно другое
     * @param string|null       $constraint `PRIMARY` у первичного ключа
     * @param class-string|null $references сущность, на первичный ключ которой ссылается колонка
     * @param bool              $unique     значение уникально в таблице
     * @param bool              $nullable   в колонке бывает NULL
     * @param int|null          $mode       маска `READ`, `WRITE`, `FIXED`; null — по умолчанию (`READ_WRITE`)
     * @param mixed             $value      значение фиксированной колонки (`FIXED`) либо условие
     *                                      `MetadataInterface::IS_NULL` / `IS_NOT_NULL` (`FixedCondition`)
     * @param class-string|null $class      класс значения колонки — код приложения с правилом в конструкторе (или
     *                                      перечисление со значениями): при записи движок строит объект из
     *                                      присланного значения атрибута над этой колонкой, отказ конструктора —
     *                                      400 (`Resource\AttributeObjectBuilder`). Колонки одного составного
     *                                      атрибута называют один класс
     */
    public function __construct(
        public string $type,
        public ?string $column = null,
        public ?string $constraint = null,
        public ?string $references = null,
        public bool $unique = false,
        public bool $nullable = false,
        public ?int $mode = null,
        public mixed $value = null,
        public ?string $class = null,
    ) {
    }

    /**
     * Описание колонки в виде элемента `COLUMNS` — его читает движок (`DataSource::getColumns()`); только заданные
     * ключи.
     *
     * @return array<string, mixed>
     */
    public function getDescription(): array
    {
        $description = ['type' => $this->type];
        if ($this->column !== null) {
            $description['column'] = $this->column;
        }
        if ($this->constraint !== null) {
            $description['constraint'] = $this->constraint;
        }
        if ($this->references !== null) {
            $description['references'] = $this->references;
        }
        if ($this->unique) {
            $description['unique'] = true;
        }
        if ($this->nullable) {
            $description['nullable'] = true;
        }
        if ($this->mode !== null) {
            $description['mode'] = $this->mode;
        }
        if ($this->value !== null) {
            $description['value'] = $this->value;
        }
        if ($this->class !== null) {
            $description['class'] = $this->class;
        }

        return $description;
    }
}
