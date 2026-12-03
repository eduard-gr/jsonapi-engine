<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation;

use Ggs\JsonApiEngine\Example\DataSource\Asset\AssetIdentifier;
use Ggs\JsonApiEngine\Example\DataSource\InsertValueList;
use Ggs\JsonApiEngine\Example\DataSource\Nullify;
use Ggs\JsonApiEngine\Example\DataSource\SetClauseList;
use PDO;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\RowList;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\range\InsertTarget;
use sad_spirit\pg_builder\nodes\range\UpdateOrDeleteTarget;
use sad_spirit\pg_builder\StatementFactory;
use sad_spirit\pg_builder\Values;

/**
 * Таблица `fuel_station`: данные топливной станции, 1:1 с объектом по `asset_id`. Чтения здесь нет: в этом
 * проекте строку станции читает движок по описанию ресурса.
 */
final class FuelStationRepository
{
    private const TABLE = 'fuel_station';

    public function __construct(
        private readonly PDO $pdo,
        private readonly StatementFactory $factory,
    ) {
    }

    /**
     * Создаёт строку станции для уже созданного объекта с переданными значениями полей;
     * остальные колонки получают значения по умолчанию.
     */
    public function insert(
        AssetIdentifier $asset_id,
        FuelStationAttribute ...$values
    ): void
    {
        $list = new InsertValueList();
        $list->add(['asset_id' => $asset_id->value]);

        foreach ($values as $field) {
            $list->addField($field);
        }

        $insert = $this->factory->insert(new InsertTarget(new QualifiedName(self::TABLE)));
        $insert->cols->replace($list->toColumns());
        $insert->values = new Values(new RowList([$list->toRow()]));

        $sql = (string) preg_replace('/\s+/', ' ', $this->factory->createFromAST($insert)->getSql());
        $this->pdo->prepare($sql)->execute($list->parameters());
        error_log(sprintf('    %s %s', $sql, json_encode($list->parameters())));
    }

    /**
     * Записывает переданные значения полей и только их: остальные колонки строки запрос не
     * трогает. Значение null в списке означает, что поля в запросе не было, и пропускается;
     * Nullify стирает колонки своего поля. Из двух значений одного поля записывается последнее.
     *
     * @return bool true, если строка записана; false, если она не изменена: строки нет, нет
     *              права записи либо писать нечего (ни одного поля). Отличить «писать нечего»
     *              может только вызывающий: он знает, пуст ли его список
     */
    public function update(
        AssetIdentifier $asset_id,
        FuelStationAttribute|Nullify|null ...$values
    ): bool
    {
        // общее: поля -> колонки и значения; имена колонок приходят только из атрибутов Column
        $set = new SetClauseList();

        foreach ($values as $field) {
            if ($field !== null) {
                $set->addField($field);
            }
        }

        if (count($set) === 0) {
            return false;
        }

        // своё: запрос строит репозиторий
        $update = $this->factory->update(
            table: new UpdateOrDeleteTarget(new QualifiedName(self::TABLE)),
            set: $set->toNodes());

        $parameters = $set->parameters() + [':ID' => $asset_id->value];
        $update->where->and(new OperatorExpression('=', new ColumnReference('asset_id'), new NamedParameter('ID')));

        $sql = (string) preg_replace('/\s+/', ' ', $this->factory->createFromAST($update)->getSql());
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        error_log(sprintf('    %s %s → %d', $sql, json_encode($parameters), $statement->rowCount()));

        return $statement->rowCount() === 1;
    }
}
