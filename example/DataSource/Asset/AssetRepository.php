<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset;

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
 * Таблица `asset`: базовая строка объекта наблюдения (машина, топливная станция). Таблица
 * полиморфная: вид объекта (`class`) говорит, какая дочерняя таблица продолжает строку.
 */
final class AssetRepository
{
    private const TABLE = 'asset';

    public function __construct(
        private readonly PDO $pdo,
        private readonly StatementFactory $factory,
    ) {
    }

    /**
     * Вид объекта по его строке; null, если строки нет.
     */
    public function findClass(AssetIdentifier $asset_id): ?AssetClassAttribute
    {
        $statement = $this->pdo->prepare('select class from asset where asset_id = :ID');
        $statement->execute([':ID' => $asset_id->value]);
        $class = $statement->fetchColumn();

        return $class === false ? null : AssetClassAttribute::from($class);
    }

    /**
     * Создаёт строку объекта с переданными значениями полей; остальные колонки получают
     * значения по умолчанию. Вид объекта обязателен, поэтому он отдельным параметром.
     */
    public function insert(
        AssetClassAttribute $class,
        AssetAttribute ...$values
    ): AssetIdentifier
    {
        $list = new InsertValueList();
        $list->addField($class);

        foreach ($values as $field) {
            $list->addField($field);
        }

        $insert = $this->factory->insert(new InsertTarget(new QualifiedName(self::TABLE)));
        $insert->cols->replace($list->toColumns());
        $insert->values = new Values(new RowList([$list->toRow()]));

        $sql = (string) preg_replace('/\s+/', ' ', $this->factory->createFromAST($insert)->getSql());
        $this->pdo->prepare($sql)->execute($list->parameters());
        $asset_id = new AssetIdentifier((int) $this->pdo->lastInsertId());
        error_log(sprintf('    %s %s → %d', $sql, json_encode($list->parameters()), $asset_id->value));

        return $asset_id;
    }

    /**
     * Записывает переданные значения полей и только их; null пропускается, Nullify стирает
     * колонки своего поля.
     *
     * @return bool true, если строка записана; false, если строки нет либо писать нечего
     */
    public function update(
        AssetIdentifier $asset_id,
        AssetAttribute|Nullify|null ...$values
    ): bool
    {
        $set = new SetClauseList();

        foreach ($values as $field) {
            if ($field !== null) {
                $set->addField($field);
            }
        }

        if (count($set) === 0) {
            return false;
        }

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
