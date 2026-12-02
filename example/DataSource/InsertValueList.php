<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\RowExpression;
use sad_spirit\pg_builder\nodes\SetTargetElement;

/**
 * Перечень колонок и значений запроса INSERT: пары «колонка => значение» (см. ColumnValueList)
 * как узлы pg_builder и как параметры. Пара к SetClauseList; общий для всех репозиториев.
 *
 * Nullify при вставке смысла не имеет (стирать нечего), но и не мешает: в колонку пишется null.
 */
final class InsertValueList extends ColumnValueList
{
    protected const PREFIX = 'VALUE_';

    /**
     * Колонки для списка `insert into t (...)`, в порядке добавления.
     *
     * @return list<SetTargetElement>
     */
    public function toColumns(): array
    {
        return array_map(
            static fn (string $column): SetTargetElement => new SetTargetElement($column),
            array_keys($this->values),
        );
    }

    /**
     * Строка `values (...)`: `:VALUE_КОЛОНКА` на каждую пару, в том же порядке, что toColumns().
     */
    public function toRow(): RowExpression
    {
        return new RowExpression(array_map(
            static fn (string $column): NamedParameter => new NamedParameter(self::parameter($column)),
            array_keys($this->values),
        ));
    }
}
