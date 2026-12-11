<?php

declare(strict_types=1);

/**
 * Пример и прототип: чужой источник (`Model\ForeignDataSource`) на месте сущности. `AbstractResource::getModel()` возвращает
 * имя такого класса так же, как имя сущности. Данные источника могут лежать где угодно (здесь — в памяти), читает их сам
 * класс; записывает ресурс над источником — своим методом, как любой ресурс, и сам решает, вызвать ли источник.
 *
 * Весь механизм — в `src`, в этом файле только источники, ресурсы и сценарии. Чтение: интерфейс
 * `Model\SelectForeignDataInterface`, узлы плана `ForeignDataScanNode` и `HashOneJoinNode` (их ставит
 * `SelectPlanner`), читатели `ForeignDataScanReader` и `HashOneJoinReader` (их ставит `ReaderBuilder`). Аргументы маршрута при чтении —
 * параметр `ReaderBuilder::execute()`. Запись: отдельных интерфейсов записи у источника в библиотеке нет — ресурс
 * реализует `Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface` и в своих методах вызывает методы
 * источника (здесь — `NotesSource::insert()`, `update()`, `delete()`), который получает через конструктор.
 *
 * `NotesSource` умеет читать и писать, `RatingsSource` и `VendorsSource` — только читать; ресурсы над ними записи не
 * объявляют.
 *
 * Правила (решения пользователя):
 *  - источник всегда отдельный лист плана: в общую строку SQL он не входит, связь с ним — соединение между потоками
 *    (Hash или Merge), в том числе связь 1:1 (`HashOneJoinNode`);
 *  - источник получает только то, что прислал клиент (условия, сортировку, поля), и аргументы маршрута; ключей
 *    родителей (`IN (…)`) он не получает. Таблица рядом с источником тоже не получает его условий: цепочка предков
 *    (CTE) на источнике обрывается;
 *  - поэтому в соединении с источником бывают связанные без главного; соединение их пропускает (как и между
 *    двумя таблицами: `HashNestJoinReader`, `MergeNestJoinReader`);
 *  - запись: место ресурса в дереве записи то же, что у ресурса над таблицей, — лист с вызовом метода ресурса;
 *    транзакции у источника нет.
 *
 * Источник — объект: описание (константы колонок с `#[EntityAttribute]`) статическое, операции — методы экземпляра. Экземпляры создаёт контейнер
 * зависимостей приложения (PSR-11, со всеми зависимостями источника); сборщики берут объект из него по имени класса.
 *
 * Чего нет: ветка с источником под 1:1 ресурсом внутри строки SQL; список связи с детьми в источнике у владельца,
 * который уже есть в базе (детей владельца находит SQL); вложенный адрес с источником на любой стороне.
 *
 * Запуск: php example/source-document.php
 */

namespace Ggs\JsonApiEngine\Example\SourceDocument;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use DateTimeInterface;
use Generator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\ForeignDataSource;
use Ggs\JsonApiEngine\Model\SelectForeignDataInterface;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNode;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNodeDraft;
use Ggs\JsonApiEngine\Plan\Select\ForeignDataScanNode;
use Ggs\JsonApiEngine\Plan\Select\JoinNode;
use Ggs\JsonApiEngine\Plan\Select\ResourceNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanPrinter;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use LogicException;
use PDO;
use Psr\Container\ContainerInterface;
use sad_spirit\pg_builder\SqlBuilderWalker;
use UnexpectedValueException;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db/connection.php';

// =====================================================================================================================
// Контракт источника
// =====================================================================================================================

/*
 * Чужой источник — наследник `Model\DataSource`, но не `DatabaseEntitySource`: стоит в `AbstractResource::getModel()` на месте сущности,
 * а данные читает и пишет своим кодом. Колонки (`#[EntityAttribute]` над константами) он описывает так же, как сущность, — любой источник
 * данных отдаёт табличное представление; `TABLE` у него нет. Описание статическое, а операции — методы объекта:
 * библиотека получает экземпляр из контейнера зависимостей (PSR-11) и вызывает их у него, поэтому у источника могут быть
 * зависимости (клиент сервиса, подключение).
 *
 * Что источник умеет читать, говорит интерфейс `SelectForeignDataInterface`. Методы записи источника — его собственное
 * дело: библиотека их не вызывает, их вызывает ресурс над источником из своих `insert()`, `update()`, `delete()`.
 *
 * По описанию колонок (`getColumns()`) работают атрибуты ресурса и сериализация. Чтение работает в колонках модели, не
 * в атрибутах: перевод «атрибут → колонка» делает библиотека. `$arguments` — аргументы маршрута как есть
 * (`/certificates/3/notes` → `['certificate_id' => 3]`); что с ними делать, решает источник.
 */

/**
 * Источник в памяти только для чтения: строки в свойстве объекта. Общая реализация `select()` для источников
 * примера; настоящий источник ходил бы в сервис или файл. Запись добавляет `WritableMemoryForeignDataSource`.
 *
 * Аргументы маршрута, совпавшие по имени с колонкой, — условие равенства. Без сортировки клиента строки идут в
 * ориентации `getReadOrientation()` наследника (null — как лежат). Каждый вызов пишется в `error_log()` (stderr),
 * чтобы видеть, когда источник вызван.
 */
abstract class MemoryForeignDataSource extends ForeignDataSource implements SelectForeignDataInterface
{
    /** @var list<array<string, mixed>> */
    protected array $rows;

    public function __construct()
    {
        $this->rows = $this->seed();
    }

    /**
     * Начальные строки источника.
     *
     * @return list<array<string, mixed>>
     */
    abstract protected function seed(): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function getRows(): array
    {
        return $this->rows;
    }

    #[\Override]
    public function select(array $columns, array $conditions, array $order, array $arguments): iterable
    {
        $this->log(method: 'select', arguments: [
            'columns' => $columns,
            'conditions' => array_map(
                static fn(array $condition): array => [...$condition, 'operator' => $condition['operator']->value],
                $conditions,
            ),
            'order' => $order,
            'arguments' => $arguments,
        ]);
        if ($order === []) {
            $order = array_map(
                static fn(string $column): array => ['column' => $column, 'descending' => false],
                static::getReadOrientation() ?? [],
            );
        }
        $rows = array_values(array_filter(
            $this->rows,
            static fn(array $row): bool => self::matches(row: $row, conditions: $conditions, arguments: $arguments),
        ));
        usort(
            $rows,
            static fn(array $left_row, array $right_row): int => self::compare(
                left_row: $left_row,
                right_row: $right_row,
                order: $order,
            ),
        );

        return array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip($columns)),
            $rows,
        );
    }

    /**
     * @param array<string, mixed>                                          $row
     * @param list<array{column: string, operator: Operator, value: mixed}> $conditions
     * @param array<string, mixed>                                          $arguments
     */
    private static function matches(array $row, array $conditions, array $arguments): bool
    {
        foreach (array_intersect_key($arguments, static::getColumns()) as $column => $value) {
            if ($row[$column] != $value) {
                return false;
            }
        }
        foreach ($conditions as $condition) {
            $actual = $row[$condition['column']];
            $expected = $condition['value'];
            if ($condition['operator'] === Operator::In) {
                if (!in_array($actual, array_map(self::getScalar(...), (array) $expected), false)) {
                    return false;
                }
                continue;
            }
            if ($condition['operator'] === Operator::IsNull) {
                if (($actual === null) !== $expected) {
                    return false;
                }
                continue;
            }
            $order = $actual <=> self::getScalar(value: $expected);
            $passed = match ($condition['operator']) {
                Operator::Eq => $order === 0,
                Operator::Ne => $order !== 0,
                Operator::Lt => $order < 0,
                Operator::Gt => $order > 0,
                Operator::Lte => $order <= 0,
                Operator::Gte => $order >= 0,
            };
            if (!$passed) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed>                          $left_row
     * @param array<string, mixed>                          $right_row
     * @param list<array{column: string, descending: bool}> $order
     */
    private static function compare(array $left_row, array $right_row, array $order): int
    {
        foreach ($order as $entry) {
            $result = $left_row[$entry['column']] <=> $right_row[$entry['column']];
            if ($result !== 0) {
                return $entry['descending'] ? -$result : $result;
            }
        }

        return 0;
    }

    /**
     * Значение условия в том виде, в каком оно лежит в строках: дата — текстом.
     */
    private static function getScalar(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function log(string $method, array $arguments): void
    {
        error_log(shortClassName(class: static::class) . "::{$method}(" . compactJson($arguments) . ')');
    }
}

/**
 * Источник в памяти с записью: к чтению `MemoryForeignDataSource` добавляет `insert()`, `update()` и `delete()`. Это
 * методы приложения, библиотека о них не знает: их вызывает ресурс над источником.
 */
abstract class WritableMemoryForeignDataSource extends MemoryForeignDataSource
{
    /**
     * @param array<string, mixed> $row колонка → значение
     * @return array<string, mixed> вставленная строка
     */
    public function insert(array $row): array
    {
        $this->log(method: 'insert', arguments: ['row' => $row]);
        $primary = static::getPrimaryKeyColumnName();
        $row = [...array_fill_keys(array_keys(static::getColumns()), null), ...$row];
        $row[$primary] ??= max([0, ...array_column($this->rows, $primary)]) + 1;
        $this->rows[] = $row;

        return $row;
    }

    /**
     * @param array<string, mixed> $key колонка → значение: строка должна совпасть по всем
     * @param array<string, mixed> $row новые значения
     * @return bool строка найдена
     */
    public function update(array $key, array $row): bool
    {
        $this->log(method: 'update', arguments: ['key' => $key, 'row' => $row]);
        $index = $this->find(key: $key);
        if ($index === null) {
            return false;
        }
        $this->rows[$index] = [...$this->rows[$index], ...$row];

        return true;
    }

    /**
     * @param array<string, mixed> $key
     * @return bool строка найдена
     */
    public function delete(array $key): bool
    {
        $this->log(method: 'delete', arguments: ['key' => $key]);
        $index = $this->find(key: $key);
        if ($index === null) {
            return false;
        }
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);

        return true;
    }

    /**
     * Номер строки с такими ключами или null.
     *
     * @param array<string, mixed> $key
     */
    private function find(array $key): ?int
    {
        foreach ($this->rows as $index => $row) {
            if (array_intersect_key($row, $key) == $key) {
                return $index;
            }
        }

        return null;
    }
}

// =====================================================================================================================
// Источники и ресурсы примера
// =====================================================================================================================

/**
 * Заметки к сертификатам, 1:N от `certificates`; читаются и пишутся. Заметка 5 ссылается на сертификат, которого в
 * базе нет.
 */
final class NotesSource extends WritableMemoryForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING)]
    public const string TEXT = 'text';

    #[EntityAttribute(type: self::BOOL)]
    public const string PINNED = 'pinned';

    #[EntityAttribute(type: self::DATETIME, nullable: true)]
    public const string CREATED_AT = 'created_at';

    #[\Override]
    public static function getReadOrientation(): array
    {
        return [self::CERTIFICATE_ID];
    }

    #[\Override]
    protected function seed(): array
    {
        return [
            self::getNote(id: 1, certificate_id: 1, text: 'Продлить', pinned: true, created_at: '2026-03-01 10:00:00'),
            self::getNote(id: 2, certificate_id: 1, text: 'Повтор', pinned: false, created_at: '2026-03-05 12:30:00'),
            self::getNote(id: 3, certificate_id: 3, text: 'Домены', pinned: false, created_at: '2026-04-11 09:15:00'),
            self::getNote(id: 4, certificate_id: 4, text: 'VIP', pinned: true, created_at: '2026-05-20 18:45:00'),
            self::getNote(id: 5, certificate_id: 999, text: 'Сирота', pinned: true, created_at: '2026-06-02 08:00:00'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function getNote(int $id, int $certificate_id, string $text, bool $pinned, string $created_at): array
    {
        return [
            self::ID => $id,
            self::CERTIFICATE_ID => $certificate_id,
            self::TEXT => $text,
            self::PINNED => $pinned,
            self::CREATED_AT => $created_at,
        ];
    }
}

/**
 * Оценка сертификата, обратная 1:1 от `certificates`: первичный ключ — `certificate_id`. Только для чтения.
 */
final class RatingsSource extends MemoryForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::INT)]
    public const string SCORE = 'score';

    #[EntityAttribute(type: self::DATETIME)]
    public const string CHECKED_AT = 'checked_at';

    #[\Override]
    public static function getReadOrientation(): array
    {
        return [self::CERTIFICATE_ID];
    }

    #[\Override]
    protected function seed(): array
    {
        return [
            ['certificate_id' => 1, 'score' => 72, 'checked_at' => '2026-02-01 00:00:00'],
            ['certificate_id' => 4, 'score' => 95, 'checked_at' => '2026-02-03 00:00:00'],
            ['certificate_id' => 999, 'score' => 10, 'checked_at' => '2026-02-04 00:00:00'],
        ];
    }
}

/**
 * Поставщики из внешней системы, только для чтения; `certificates.provider_id` хранит их id. У поставщика 5
 * сертификатов нет.
 */
final class VendorsSource extends MemoryForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::STRING)]
    public const string COUNTRY = 'country';

    #[\Override]
    public static function getReadOrientation(): array
    {
        return [self::ID];
    }

    #[\Override]
    protected function seed(): array
    {
        return [
            ['id' => 1, 'name' => 'GiftCard Pro', 'country' => 'LV'],
            ['id' => 2, 'name' => 'Подарочный Дом', 'country' => 'LV'],
            ['id' => 3, 'name' => 'CertExpress', 'country' => 'US'],
            ['id' => 4, 'name' => 'Бонус Плюс', 'country' => 'EE'],
            ['id' => 5, 'name' => 'Empty Vendor', 'country' => 'LV'],
        ];
    }
}

/**
 * `note`: ресурс над источником `NotesSource`. Создаётся, изменяется и удаляется своими методами: каждый переводит
 * операцию в колонки и вызывает источник, который получил через конструктор. Колонки связи с родителем (`$link`) при
 * вставке записываются, при изменении и удалении входят в ключ поиска — чужая заметка «не найдена».
 */
#[ResourceAttribute('id', column: NotesSource::ID)]
#[ResourceAttribute('text', column: NotesSource::TEXT)]
#[ResourceAttribute('pinned', column: NotesSource::PINNED, filter: [Operator::Eq])]
#[ResourceAttribute('created_at', column: NotesSource::CREATED_AT, filter: [Operator::Gte], sort: true)]
final class NoteResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    public function __construct(
        private NotesSource $source,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'note';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return NotesSource::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $row = $this->source->insert(row: [...self::getRow(attributes: $operation->attributes), ...$link]);

        return [NotesSource::ID => $row[NotesSource::ID]];
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $key = [NotesSource::ID => $operation->identity->id, ...$link];

        return $this->source->update(key: $key, row: self::getRow(attributes: $operation->attributes))
            ? [NotesSource::ID => $operation->identity->id]
            : [];
    }

    #[\Override]
    public function delete(DeleteOperation $operation, array $link): array
    {
        return $this->source->delete(key: [NotesSource::ID => $operation->identity->id, ...$link])
            ? [NotesSource::ID => $operation->identity->id]
            : [];
    }

    /**
     * Присланные атрибуты → колонки источника.
     *
     * @return array<string, mixed>
     */
    private static function getRow(AttributeValues $attributes): array
    {
        $row = [];
        if ($attributes->has('text')) {
            $row[NotesSource::TEXT] = $attributes->getString('text');
        }
        if ($attributes->has('pinned')) {
            $row[NotesSource::PINNED] = $attributes->getBool('pinned');
        }

        return $row;
    }
}

/**
 * `rating`: ресурс над источником `RatingsSource`, id — id сертификата.
 */
#[ResourceAttribute('id', column: RatingsSource::CERTIFICATE_ID)]
#[ResourceAttribute('score', column: RatingsSource::SCORE, filter: [Operator::Gte])]
#[ResourceAttribute('checked_at', column: RatingsSource::CHECKED_AT)]
final class RatingResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'rating';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return RatingsSource::class;
    }
}

/**
 * `vendor`: ресурс над источником `VendorsSource`; его дети `certificates` лежат в базе.
 */
#[ResourceAttribute('id', column: VendorsSource::ID)]
#[ResourceAttribute('name', column: VendorsSource::NAME)]
#[ResourceAttribute('country', column: VendorsSource::COUNTRY, filter: [Operator::Eq])]
final class VendorResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'vendor';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'certificates' => new OneToMany(
                resource: CertificateCardResource::class,
                relation: [VendorsSource::ID, CertificatesEntity::PROVIDER_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return VendorsSource::class;
    }
}

/**
 * `certificate` прототипа: таблица `certificates` со связями на источники — `vendor` (N:1, внешний ключ), `rating`
 * (обратная 1:1), `notes` (1:N) — и на таблицу `domains` (1:N).
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE, filter: [Operator::Eq])]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq])]
final class CertificateCardResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'certificate';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'vendor' => new ManyToOne(
                resource: VendorResource::class,
                relation: [CertificatesEntity::PROVIDER_ID, VendorsSource::ID],
            ),
            'rating' => new OneToOne(
                resource: RatingResource::class,
                relation: [CertificatesEntity::ID, RatingsSource::CERTIFICATE_ID],
            ),
            'notes' => new OneToMany(
                resource: NoteResource::class,
                relation: [CertificatesEntity::ID, NotesSource::CERTIFICATE_ID],
            ),
            'domains' => new OneToMany(
                resource: DomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}

// =====================================================================================================================
// Печать и сценарии
// =====================================================================================================================

function shortClassName(string $class): string
{
    return substr((string) strrchr('\\' . $class, '\\'), 1);
}

function compactJson(mixed $value): string
{
    return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function json(mixed $value): string
{
    return (string) json_encode(
        $value,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    );
}

/**
 * Дерево описания (`explain()`) без пространств имён и в компактном виде.
 *
 * @param array<string, mixed> $explain
 */
function executionTree(array $explain, string $indent = ''): string
{
    $label = shortClassName(class: (string) $explain['node']);
    $inputs = [];
    foreach ($explain as $name => $value) {
        if ($name === 'node') {
            continue;
        }
        if (is_array($value) && isset($value['node'])) {
            $inputs[$name] = $value;
            continue;
        }
        $label .= " {$name}=" . (is_string($value) ? shortClassName(class: $value) : compactJson($value));
    }
    $output = "{$indent}{$label}\n";
    foreach ($inputs as $name => $input) {
        $output .= "{$indent}  {$name}:\n" . executionTree(explain: $input, indent: "{$indent}    ");
    }

    return $output;
}

/**
 * SQL каждого запроса плана сверху вниз; у источника SQL нет — он помечен строкой.
 */
function queries(ResourceNode|EntityScanNodeDraft|EntityScanNode|ForeignDataScanNode|JoinNode $node): string
{
    if ($node instanceof JoinNode) {
        return queries(node: $node->outer) . queries(node: $node->inner);
    }
    if ($node instanceof EntityScanNode) {
        $sql = (string) preg_replace('/\s+/', ' ', $node->select->dispatch(new SqlBuilderWalker()));

        return "  sql: {$sql}\n" . ($node->parameters === [] ? '' : '       ' . compactJson($node->parameters) . "\n");
    }
    if ($node instanceof ForeignDataScanNode) {
        return '  source: ' . shortClassName(class: $node->getDataSource()) . "\n";
    }

    return '';
}

/**
 * Контейнер с новыми объектами источников примера — по набору на сценарий — и объектами ресурсов: сборщики берут
 * из него и те, и другие по имени класса.
 */
function container(PDO $pdo): ContainerInterface
{
    // Источник заметок один на сценарий: его получает и сборщик чтения, и ресурс заметки, который в него пишет
    $notes = new NotesSource();

    return new ArrayContainer(
        services: [
            $notes,
            new RatingsSource(),
            new VendorsSource(),
            ...ExampleResources::getAll(pdo: $pdo),
            new NoteResource(
                source: $notes,
            ),
            new RatingResource(),
            new VendorResource(),
            new CertificateCardResource(
                pdo: $pdo,
            ),
        ],
    );
}

/**
 * Сценарий выборки: URL → дерево запроса → план → документ; вызовы источников — в stderr.
 *
 * @param class-string<AbstractResource> $resource корневой ресурс
 * @param array<string, mixed>   $arguments аргументы маршрута
 */
function select(PDO $pdo, string $title, string $resource, string $url, array $arguments = []): void
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    echo "\n######## {$title}\nGET {$url}", $arguments === [] ? '' : '   arguments: ' . compactJson($arguments), "\n\n";

    $tree = new QueryParser()->parse(resource: $resource, query_request: new QueryRequest(
        include: $query['include'] ?? null,
        fields: $query['fields'] ?? [],
        filter: $query['filter'] ?? [],
        sort: $query['sort'] ?? null,
    ));
    $plan = new SelectPlanner()->plan(tree: $tree)['sql'];
    echo "#### plan\n", SelectPlanPrinter::getTree(node: $plan), "\n#### queries\n", queries(node: $plan), "\n";

    $builder = new ReaderBuilder(
        pdo: $pdo,
        container: container(pdo: $pdo),
    );
    $document = json($builder->execute(plan: $plan, arguments: $arguments));
    echo "#### document\n{$document}\n";
}

/**
 * Сценарий записи: дерево операций → план → дерево исполнителей → состояние источника; вызовы источников — в stderr.
 *
 * @param class-string<AbstractResource>     $resource корневой ресурс
 * @param list<WriteOperation>       $statements    корни дерева операций (от `WriteDocumentParser`)
 * @param class-string<MemoryForeignDataSource> $source источник, состояние которого печатается
 */
function write(PDO $pdo, string $title, string $resource, array $statements, string $source): void
{
    echo "\n######## {$title}\n\n";
    $plan = new WritePlanner()->plan(resource: $resource, statements: $statements);
    $container = container(pdo: $pdo);
    /** @var MemoryForeignDataSource $state */
    $state = $container->get(id: $source);
    $builder = new WriterBuilder(
        pdo: $pdo,
        lock: false,
        container: $container,
    );
    $writer = $builder->getRoot(plan: $plan, statements: $statements);
    echo "#### execution tree\n", executionTree(explain: $writer->explain()), "\n";

    $before = $state->getRows();
    $pdo->beginTransaction();
    try {
        echo "#### keys\n";
        foreach ($writer->execute() as $keys) {
            echo '  ', compactJson($keys), "\n";
        }
    } catch (WriteNotFoundException $exception) {
        echo "#### response\n", json(['errors' => [$exception->toError()]]), "\n";
    } finally {
        // База откатывается; источник в транзакции не участвует — в каждом сценарии источники создаются заново
        $pdo->rollBack();
    }
    echo "\n#### ", shortClassName(class: $source), ": rows before → after\n";
    foreach (stateChanges(before: $before, after: $state->getRows(), primary: $source::getPrimaryKeyColumnName()) as $line) {
        echo "  {$line}\n";
    }
}

/**
 * Отличия двух состояний источника построчно.
 *
 * @param list<array<string, mixed>> $before
 * @param list<array<string, mixed>> $after
 * @return list<string>
 */
function stateChanges(array $before, array $after, string $primary): array
{
    $before = array_column($before, null, $primary);
    $after = array_column($after, null, $primary);
    $lines = [];
    foreach ($before + $after as $id => $ignored_row) {
        $old = $before[$id] ?? null;
        $new = $after[$id] ?? null;
        if ($old === $new) {
            continue;
        }
        $lines[] = ($old === null ? '(нет)' : compactJson($old))
            . ' → ' . ($new === null ? '(нет)' : compactJson($new));
    }

    return $lines === [] ? ['без изменений'] : $lines;
}

// Файл подключён другим примером (`require` из `user-profile.php`): нужны только классы и функции прототипа, сценарии
// ниже не запускаются
if (realpath((string) $_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

// ---------------------------------------------------------------------------------------------------------------------
// Описания прототипа проходят те же проверки, что и обычные: источник — сущность, ресурс над ним — обычный ресурс

foreach ([NotesSource::class, RatingsSource::class, VendorsSource::class] as $source_class) {
    $source_class::validate();
}
// CertificateCardResource не проверяется: validate() ресурса с OneToOne сейчас падает (известная ошибка
// OneToOne::$filter в src/AbstractResource.php, с прототипом не связана)
foreach ([NoteResource::class, RatingResource::class, VendorResource::class] as $resource_class) {
    $resource_class::validate();
}

$pdo = \getPDO();

// ---------------------------------------------------------------------------------------------------------------------
// Выборка

// 1. Источник — корень: условие и сортировка клиента уходят в select() в колонках
select(
    pdo: $pdo,
    title: '1. source as the root',
    resource: NoteResource::class,
    url: '/notes?filter[pinned]=true&sort=-created_at',
);

// 2. Вложенный маршрут: id сертификата — аргумент маршрута, его применяет сам источник
select(
    pdo: $pdo,
    title: '2. source as the root, route argument',
    resource: NoteResource::class,
    url: '/certificates/3/notes',
    arguments: ['certificate_id' => 3],
);

// 3. Таблица — корень, источники вокруг: vendor (N:1, справочник целиком), rating (1:1 — вынесен из строки,
//    HashOneJoinNode), notes (1:N, слияние: оба потока по ключу), domains (1:N, таблица, CTE родителя как раньше).
//    Источники читают всё, что прошло условия клиента; лишнее (заметка и оценка сертификата 999) отбрасывает
//    соединение
select(
    pdo: $pdo,
    title: '3. table as the root, sources around it',
    resource: CertificateCardResource::class,
    url: '/certificates?include=vendor,rating,notes,domains&filter[code]=CERT-2026-00001'
        . '&fields[certificate]=code,vendor&fields[domain]=domain_name&fields[note]=text&fields[vendor]=name',
);

// 4. Источник — родитель таблицы: у запроса сертификатов нет CTE родителя, только условие клиента (status);
//    сертификаты поставщиков, не прошедших фильтр country, отбрасывает соединение
select(
    pdo: $pdo,
    title: '4. source as the parent of a table',
    resource: VendorResource::class,
    url: '/vendors?include=certificates&filter[country]=LV&filter[certificates.status]=ACTIVE'
        . '&fields[certificate]=code,status',
);

// ---------------------------------------------------------------------------------------------------------------------
// Запись

// 5. POST /notes: ресурс заметки вызывает insert() источника
write(
    pdo: $pdo,
    title: '5. POST /notes',
    resource: NoteResource::class,
    statements: new InsertDocumentParser()->parse(
        document: ['data' => ['type' => 'note', 'attributes' => ['text' => 'Новая заметка', 'pinned' => false]]],
        schema: DeclaredSchema::of(resource: NoteResource::class),
    ),
    source: NotesSource::class,
);

// 6. PATCH /notes/2
write(
    pdo: $pdo,
    title: '6. PATCH /notes/2',
    resource: NoteResource::class,
    statements: [
        new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'note', 'id' => '2', 'attributes' => ['pinned' => true]]],
            schema: DeclaredSchema::ofAddress(resource: NoteResource::class, id: '2'),
        ),
    ],
    source: NotesSource::class,
);

// 7. PATCH /notes/99: источник заметку не находит, метод ресурса возвращает пустые ключи — библиотека отвечает 404
write(
    pdo: $pdo,
    title: '7. PATCH /notes/99 (no such note)',
    resource: NoteResource::class,
    statements: [
        new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'note', 'id' => '99', 'attributes' => ['pinned' => true]]],
            schema: DeclaredSchema::ofAddress(resource: NoteResource::class, id: '99'),
        ),
    ],
    source: NotesSource::class,
);

// 8. DELETE /notes/4
write(
    pdo: $pdo,
    title: '8. DELETE /notes/4',
    resource: NoteResource::class,
    statements: [new DeleteDocumentParser()->parse(schema: DeclaredSchema::ofAddress(resource: NoteResource::class, id: '4'))],
    source: NotesSource::class,
);

// 9. POST /certificates с заметкой в included: сертификат пишет в таблицу его метод, заметку — её метод в источник;
//    ключ нового сертификата приходит заметке колонкой связи (`$link`). База откатывается, источник — нет
write(
    pdo: $pdo,
    title: '9. POST /certificates with a note in included (table parent, source child)',
    resource: CertificateCardResource::class,
    statements: new InsertDocumentParser()->parse(
        document: [
            'data' => [
                'type' => 'certificate',
                'attributes' => ['code' => 'CERT-SOURCE-1', 'nominal' => '100.00'],
                'relationships' => [
                    'vendor' => ['data' => ['type' => 'vendor', 'id' => '1']],
                    'notes' => ['data' => [['type' => 'note', 'lid' => 'n1']]],
                ],
            ],
            'included' => [
                [
                    'type' => 'note',
                    'lid' => 'n1',
                    'attributes' => ['text' => 'Создана вместе с сертификатом', 'pinned' => true],
                ],
            ],
        ],
        schema: DeclaredSchema::of(resource: CertificateCardResource::class),
    ),
    source: NotesSource::class,
);

// 10. POST /ratings: ресурс rating записи не объявляет (нет `InsertInterface`) — парсер отклоняет документ до плана
//     и до источника
echo "\n######## 10. POST /ratings (read-only resource)\n\n";
try {
    new InsertDocumentParser()->parse(
        document: ['data' => ['type' => 'rating', 'attributes' => ['score' => 50]]],
        schema: DeclaredSchema::of(resource: RatingResource::class),
    );
} catch (InvalidDocumentException $exception) {
    echo "#### response\n", json(['errors' => [$exception->toError()]]), "\n";
}
