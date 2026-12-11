<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Model\RowLock;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use LogicException;
use PDO;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\enums\LockingStrength;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\LockingElement;
use sad_spirit\pg_builder\nodes\OrderByElement;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\TargetElement;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\range\RelationReference;

/**
 * Связь по владению «один ко многим» при записи у владельца, который уже есть в базе: список связи в документе — её
 * полный состав, и узел приводит к нему состав детей владельца. Общий предок двух исполнителей; строит
 * `WriterBuilder` по наследнику `Plan\Write\AbstractEntityReplaceJoinNode` с тем же именем.
 *
 * Поток: операция владельца с поддеревом + `$link` → `parent` → ключи владельца → шаг замены наследника
 * (`replace()`) → дети из документа в `child` с `link = [relation[1] => ключ владельца]` по порядку → ключи владельца
 * наверх. Связи у операции нет — только `parent`, детей не трогают.
 *
 * Общее у наследников: проверка списка и обход детей; своё — что делать с детьми владельца, которых клиент не назвал:
 *  - `EntityManualReplaceJoinWriter` (ресурс детей реализует `Resource\DeleteInterface`) отправляет операцию
 *    удаления каждого в `child` — удаляет метод `delete()` ресурса;
 *  - `EntityThrowIfUnlistedJoinWriter` (ресурс детей удалять нельзя) отказывает (403).
 * Запрос самого узла — только чтение детей владельца; удаления своим запросом нет.
 *
 * Названные дети — операции с `id` (`UpdateOperation`, `KeepOperation`). Что названный принадлежит владельцу,
 * наследник проверяет сравнением с детьми владельца из базы (`getOwnedChildIds()`, `throwIfNotOwned()`): названного
 * нет среди них (чужой или несуществующий) — `WriteNotFoundException` (404) с его id, до любого удаления и изменения.
 * Поэтому оставленный ребёнок (`KeepOperation`) в `child` не уходит — его принадлежность уже проверена, отдельного
 * запроса на него нет; в `child` уходят изменяемые и новые.
 *
 * Владелец только что вставлен (`InsertOperation`: новый ребёнок со своими детьми прошёл через то же место, что и
 * существующие) — детей в базе у него нет: шаг замены пропускается целиком, новые дети сразу уходят в `child`.
 * Существующих детей у нового владельца парсер не допускает.
 *
 * Строки детей владельца читаются с `FOR UPDATE` и остаются заблокированными до конца транзакции: другой запрос не
 * изменит и не удалит их, пока узел сверяет список и пишет. В PostgreSQL для этого роли нужно право `UPDATE` на
 * таблицу детей, а под RLS запрос видит только строки, проходящие политику изменения. Сущность детей, у роли на
 * таблицу которой такого права нет, объявляет `#[Entity(lock: RowLock::None)]` (`Model\RowLock`): дети читаются
 * обычным `SELECT`, сверка списка, удаление неназванных и отказы — те же; но другой запрос может изменить или удалить
 * ребёнка между чтением и записью, и тогда отказ (404 названного ребёнка) придёт уже посреди записи. У сборщика
 * выключателя нет — целевая база PostgreSQL; SQLite в тестах получает запрос через обёртку, которая блокировку
 * вырезает (`Example\Database\SqlitePdo`).
 *
 * Ограничения: главная таблица ребёнка — сущность (`DatabaseEntitySource`) с колонкой связи; ребёнка над чужим
 * источником план сюда не ставит. Читаются ВСЕ дети владельца: при полном списке это столько же id, сколько прислал
 * клиент. Сравнение — `array_diff`, он строит временную хеш-таблицу (1000 детей — около 0,1 мс; 100 000 — десятки
 * миллисекунд и около 8 МБ). При нескольких чужих id отказ называет первого по документу. Ребёнок, добавленный
 * другим запросом после чтения, блокировкой не остановлен и останется. Несколько связей одного владельца идут по
 * очереди: отказ во второй приходит после записи детей первой — откатить её должна транзакция вызывающего.
 */
abstract readonly class AbstractEntityReplaceJoinWriter implements PushExecutorInterface
{
    /**
     * @param array{0: string, 1: string}    $relation [колонка владельца, колонка ребёнка]
     * @param class-string<AbstractResource> $resource ресурс детей связи
     * @param PushExecutorInterface|null     $child    место детей; `null` — по документу в него нечего отправлять
     */
    public function __construct(
        protected PDO $pdo,
        protected string $name,
        protected array $relation,
        protected string $resource,
        protected PushExecutorInterface $parent,
        protected ?PushExecutorInterface $child,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $keys = $this->parent->push($operation, $link);
        $relationship = $operation->getRelationship(name: $this->name);
        if ($relationship === null) {
            return $keys;
        }
        $parent_key = $keys[$this->relation[0]]
            ?? throw new LogicException("No key {$this->relation[0]} for {$this->name}");
        $child_link = [$this->relation[1] => $parent_key];

        // У только что вставленного владельца детей в базе нет: сверять и удалять нечего
        if (!$operation instanceof InsertOperation) {
            $listed = [];
            foreach ($relationship->children as $child) {
                if ($child instanceof UpdateOperation || $child instanceof KeepOperation) {
                    $listed[] = $child->identity->id;
                }
            }
            $this->replace(parent_key: (int) $parent_key, listed: $listed, link: $child_link);
        }

        foreach ($relationship->children as $child) {
            // Оставленный ребёнок: менять нечего, принадлежность владельцу проверил шаг замены
            if ($child instanceof KeepOperation) {
                continue;
            }
            $this->getChildPlace()->push($child, $child_link);
        }

        return $keys;
    }

    /**
     * Шаг замены: проверить, что названные дети принадлежат владельцу, и поступить с неназванными так, как положено
     * этому узлу. Вызывается до детей из документа и только для владельца, который уже был в базе.
     *
     * @param list<int>            $listed id названных детей, в порядке документа
     * @param array<string, mixed> $link   привязка детей к владельцу: `[relation[1] => ключ владельца]`
     * @throws WriteNotFoundException если названный ребёнок не принадлежит владельцу
     */
    abstract protected function replace(int $parent_key, array $listed, array $link): void;

    /**
     * Место детей. Входа нет, когда по документу в него нечего отправлять; операция, для которой он всё же
     * понадобился, — ошибка плана.
     */
    protected function getChildPlace(): PushExecutorInterface
    {
        return $this->child ?? throw new LogicException("No child place for {$this->name}");
    }

    /**
     * Проверка списка: каждый названный ребёнок принадлежит владельцу. Названный, которого нет среди детей владельца
     * (чужой или несуществующий), — `WriteNotFoundException` (404) с его id; при нескольких — с первым по документу.
     * Запросов не делает: сравнивает два списка id одним `array_diff`.
     *
     * @param list<int> $listed id названных детей, в порядке документа
     * @param list<int> $owned  id детей владельца из базы
     */
    protected function throwIfNotOwned(array $listed, array $owned): void
    {
        $foreign = array_diff($listed, $owned);
        if ($foreign === []) {
            return;
        }
        $id = reset($foreign);
        throw new WriteNotFoundException(
            type: $this->resource::getType(),
            id: $id,
            detail: $this->resource::getType() . " {$id} not found",
        );
    }

    /**
     * Первичные ключи всех детей владельца по возрастанию: один `SELECT <pk> FROM <главная таблица ребёнка> WHERE
     * <relation[1]> = :parent_key ORDER BY <pk> FOR UPDATE` с условием сущности (`getCondition()`); без `FOR UPDATE`,
     * если сущность детей объявила `RowLock::None`. Список клиента в запрос не уходит: текст запроса один при любой
     * длине списка.
     *
     * @return list<int>
     */
    protected function getOwnedChildIds(int $parent_key): array
    {
        $entity = $this->getEntity();
        $primary = $entity::getColumn($this->resource::getPrimaryKeyColumnName());

        $select = new Select(new TargetList([new TargetElement(new ColumnReference($primary))]));
        $select->from[] = new RelationReference(new QualifiedName(...$entity::TABLE));
        $select->where->and(new OperatorExpression(
            '=',
            new ColumnReference($entity::getColumn($this->relation[1])),
            new NamedParameter('parent_key'),
        ));
        $condition = $entity::getCondition();
        if ($condition !== null) {
            $select->where->and($condition);
        }
        $select->order[] = new OrderByElement(new ColumnReference($primary));
        if ($entity::getLock() === RowLock::ForUpdate) {
            $select->locking[] = new LockingElement(LockingStrength::UPDATE);
        }

        return array_map(
            static fn(array $row): int => (int) $row[$primary],
            StatementRunner::run(pdo: $this->pdo, statement: $select, parameters: ['parent_key' => $parent_key]),
        );
    }

    /**
     * Главная таблица ребёнка; колонка связи должна быть в ней.
     *
     * @return class-string<DatabaseEntitySource>
     */
    protected function getEntity(): string
    {
        $entity = ModelTree::of($this->resource)->getRootEntity()
            ?? throw new LogicException("{$this->resource}: invalid model");
        if (!isset($entity::getColumns()[$this->relation[1]])) {
            throw new LogicException("{$entity}: link column {$this->relation[1]} is not in the main table");
        }

        return $entity;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'relation' => $this->relation,
            'resource' => $this->resource,
            'parent' => $this->parent->explain(),
            'child' => $this->child?->explain(),
        ];
    }
}
