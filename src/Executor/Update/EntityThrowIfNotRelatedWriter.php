<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Update;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use LogicException;
use PDO;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\TargetElement;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\SqlBuilderWalker;

/**
 * Проверка связи-ссылки перед изменением: один `SELECT` по модели ресурса места — есть ли строка с id из операции,
 * у которой колонка ссылки равна id цели из той же операции. Строит `WriterBuilder` по
 * `Plan\Update\EntityThrowIfNotRelatedNode`.
 *
 * Поток: операция ресурса места с операцией цели в связи `name` → `SELECT <pk> FROM <модель ресурса места> WHERE
 * <pk> = :id AND <relation[0]> = :key` → строка есть — операция идёт в `input` как есть (с той же привязкой
 * `$link`), его ключи возвращаются наверх; строки нет — `WriteNotFoundException` (404) с именем цели, `input` не
 * вызывается: в базе ничего не изменено. Связи у операции нет — проверять нечего, операция идёт дальше.
 *
 * Оба id — из запроса клиента (ресурс места из адреса или документа, цель из документа), поэтому проверка стоит до
 * любых изменений и от `update()` ресурсов ничего не требует. `FROM` и колонки строит `ModelTree` ресурса места:
 * колонка ссылки может лежать в присоединённой таблице (`account LEFT JOIN account_credential`), условие сущностей
 * (`getCondition()`) применяется само. Запрос — подготовленный, напрямую через PDO (не через `StatementRunner`:
 * ограничений базы `SELECT` не нарушает, превращать ошибки не во что); оба параметра — целые id, они передаются
 * массивом в `execute()`; `false` от `fetchColumn()` значит «строки нет» — выбирается первичный ключ, а он не
 * бывает `NULL`. В журнал запрос не пишется.
 *
 * Ограничения: привязка места (`$link` от родителя или маршрута) в условие не входит — её проверяет само изменение
 * ресурса места, уже после этой проверки; отказ не различает «ресурса места нет» и «он ссылается на другую цель» —
 * в обоих случаях названа цель; строка не блокируется — между проверкой и изменением её защищает только транзакция
 * вызывающего и её уровень изоляции. На PostgreSQL не запускалось.
 */
final readonly class EntityThrowIfNotRelatedWriter implements PushExecutorInterface
{
    /**
     * @param class-string<AbstractResource> $resource ресурс места — тот, у кого колонка ссылки
     * @param class-string<AbstractResource> $target   цель ссылки
     * @param string                         $name     имя связи у ресурса места
     * @param array{0: string, 1: string}    $relation [колонка ссылки у ресурса места, первичный ключ цели]
     */
    public function __construct(
        private PDO $pdo,
        private string $resource,
        private string $target,
        private string $name,
        private array $relation,
        private PushExecutorInterface $input,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $relationship = $operation->getRelationship(name: $this->name);
        if ($relationship === null || $relationship->children === []) {
            return $this->input->push($operation, $link);
        }
        $child = $relationship->children[0];
        if (!$operation instanceof UpdateOperation || !$child instanceof UpdateOperation) {
            throw new LogicException("{$this->resource}::{$this->name}: the relationship check needs two UpdateOperation");
        }
        $id = $operation->identity->id;
        $target_id = $child->identity->id;

        $tree = ModelTree::of($this->resource);
        $primary = $this->resource::getPrimaryKeyColumnName();
        $column = $this->relation[0];
        $select = new Select(new TargetList([new TargetElement($tree->getExpression($primary, 't0'))]));
        $select->from[] = $tree->getFrom('t0', [
            $primary => true,
            $column => true,
        ]);
        $select->where->and(new OperatorExpression(
            '=',
            $tree->getExpression($primary, 't0'),
            new NamedParameter('id'),
        ));
        $select->where->and(new OperatorExpression(
            '=',
            $tree->getExpression($column, 't0'),
            new NamedParameter('key'),
        ));
        // Подготовленный запрос напрямую через PDO: выбирается первичный ключ, он не бывает NULL, поэтому `false`
        // от fetchColumn() — это только «строки нет»
        $statement = $this->pdo->prepare($select->dispatch(new SqlBuilderWalker()));
        $statement->execute([
            'id' => $id,
            'key' => $target_id,
        ]);

        if ($statement->fetchColumn() === false) {
            $type = $this->target::getType();

            throw new WriteNotFoundException(
                type: $type,
                id: $target_id,
                detail: "{$type} {$target_id} is not related to {$this->resource::getType()} {$id}",
            );
        }

        return $this->input->push($operation, $link);
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'resource' => $this->resource,
            'target' => $this->target,
            'name' => $this->name,
            'relation' => $this->relation,
            'input' => $this->input->explain(),
        ];
    }
}
