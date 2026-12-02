<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\lists\SetClauseList as PgSetClauseList;
use sad_spirit\pg_builder\nodes\SetTargetElement;
use sad_spirit\pg_builder\nodes\SingleSetClause;

/**
 * Перечень SET запроса UPDATE: пары «колонка => значение» (см. ColumnValueList) как узлы
 * pg_builder и как параметры. Общий для всех репозиториев.
 *
 * Одноимённый класс pg_builder (список узлов) подключён как PgSetClauseList.
 */
final class SetClauseList extends ColumnValueList
{
    /** Префикс отделяет значения SET от параметров условий (`:ID`). */
    protected const PREFIX = 'SET_';

    /**
     * Узлы для запроса: `колонка = :SET_КОЛОНКА` на каждую пару.
     */
    public function toNodes(): PgSetClauseList
    {
        $nodes = new PgSetClauseList();

        foreach (array_keys($this->values) as $column) {
            $nodes[] = new SingleSetClause(
                new SetTargetElement($column),
                new NamedParameter(self::parameter($column)),
            );
        }

        return $nodes;
    }
}
