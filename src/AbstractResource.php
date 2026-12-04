<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine;

use Ggs\JsonApiEngine\Model\MetadataInterface;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Resource\AttributeObjectBuilder;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\Relationship;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Базовый класс описания ресурса JSON:API: тип, атрибуты, связи, модель данных и сериализация.
 *
 * Наследник описывает ресурс так:
 *  - атрибуты — PHP-атрибутами над классом, по строке на атрибут: `#[ResourceAttribute('code', column: …)]`
 *    (`Resource\ResourceAttribute`; первым идёт имя в API). `type`, `nullable` и `PRIMARY` берутся из колонки
 *    сущности, в строке — только то, чего сущность не знает. Читает и дополняет их `getAttributes()`;
 *  - тип и разрешённые методы записи — статическими методами `getType()` и `getMethods()`: оба абстрактные, их
 *    объявляет каждый ресурс; `getMethods()` — маска `INSERT`, `UPDATE`, `DELETE` (см. `isMethodAllowed()`), у
 *    ресурса «только чтение» — `return 0;`;
 *  - связи и модель данных — статическими методами `getRelationships()` и `getModel()`.
 * Имя атрибута и связи записано один раз (первый аргумент `#[ResourceAttribute]`, ключ `getRelationships()`),
 * констант имён нет. Ресурс, чьё описание атрибутов собирается кодом (берёт атрибуты другого ресурса), вместо строк
 * над классом переопределяет `getAttributes()` и возвращает массив `имя => new ResourceAttribute(…)`. Ресурс из
 * строки запроса собирает `Executor\Select\SerializeReader` по этому описанию.
 *
 * Движок читает описания атрибутов через `getAttribute()`/`getAttributeMap()`: карта класса собирается один раз за
 * процесс.
 *
 * Атрибут «только запись» — `mode: self::WRITE` без `READ` (пароль, PIN): клиент присылает его в документе записи,
 * как любой другой (он есть в `$operation->attributes`, движок пишет его в колонку, если ресурс не пишет себя сам),
 * но не получает. Его нет в `getPublicAttributes()` — значит, нет в ответе и в SQL чтения, а назвать его в `fields`
 * нельзя (400); фильтровать и сортировать по нему нельзя (`getFilterOperators()` — пусто, `isSortable()` — false).
 * `validate()`: такой атрибут не `PRIMARY`, не `OPTIONAL`, без `filter` и `sort`; составному `SerializeInterface`
 * для него не нужен. Значение движок не преобразует: хеширование пароля — дело своего кода записи ресурса.
 *
 * Атрибут типа `json` (над колонкой `type: self::JSON` или с `type: self::JSON` у самого атрибута) — объект, список
 * или скаляр JSON одной колонки, без своего кода: `SerializeReader` разбирает текст колонки, парсер записи принимает
 * составное значение, `ResourceDeserializer` пишет его текстом JSON. Значение читается и пишется целиком — колонка
 * заменяется, ключи не сливаются. Фильтровать и сортировать по нему нельзя, `PRIMARY` он быть не может
 * (`validate()`). Ресурсу со своим кодом записи значение доступно через `AttributeValues::getArray()`.
 *
 * Класс значения — параметр `class` атрибута (`#[ResourceAttribute('vin', column: VehiclesEntity::VIN, class:
 * VinAttribute::class)]`): правило значения записано один раз, в конструкторе класса приложения; это правило входа
 * от клиента, поэтому называет его ресурс, а не колонка сущности. При записи парсер строит объект из присланного
 * значения (`Resource\AttributeObjectBuilder`) — плохое значение отклоняется до первого запроса (400), а ресурс со
 * своим кодом записи берёт готовый объект: `$operation->attributes->getObject('vin')`, `getObjects()`. У составного
 * атрибута класс один на все его колонки, члены значения идут в конструктор по именам (`location` →
 * `new LocationAttribute(latitude: …, longitude: …)`). Ресурс, который пишет движок, проверяется тем же классом, но
 * в колонку идёт присланное значение, а не объект. `validate()` сверяет класс с атрибутом: класс существует, атрибут
 * записываемый (`WRITE`), число и типы параметров конструктора, перечисление — со значениями. Два ресурса над одной
 * колонкой называют класс каждый сам: забытый `class` — значение без проверки.
 *
 * Обязательность — параметр атрибута `required`: маска операций записи, в которых клиент обязан прислать атрибут
 * (`required: self::INSERT` — у каждого нового ресурса, `self::INSERT | self::UPDATE` — ещё и в каждом
 * изменении; без параметра атрибут необязательный). Биты те же, что у `getMethods()`: «разрешено» и «обязательно»
 * записываются одним словарём. Требуется присутствие в документе; у нового ресурса (`INSERT`) — значение, не
 * `null`, даже при `nullable`; в изменении (`UPDATE`) `null` разрешает `nullable`.
 * То же у связи — параметр `required` (`Resource\Relationship`): связь должна быть прислана непустой. Проверяет
 * `Parser\Write\WriteDocumentParser` по форме документа, до первого запроса (400); правило действует по операции
 * самого ресурса — и для корня, и для ресурса из `included`. Что объект остаётся полным после создания, оно не
 * гарантирует: обязательное только при `INSERT` потом можно обнулить (`nullable`) или удалить (детей связи).
 * `validate()`: маска — только `INSERT` и `UPDATE` и только разрешённые в `getMethods()`; атрибут с `WRITE`, не
 * `PRIMARY`; связь — та, что пишется через ресурс.
 *
 * Описание статическое (PHP-атрибуты класса и статические методы): парсер, планировщик и план ссылаются на ресурс по `::class`
 * и объект не создают. Экземпляр нужен исполнителям, которые работают с данными: его создаёт контейнер зависимостей
 * приложения (PSR-11) вместе с зависимостями конструктора ресурса, а берут `ReaderBuilder` (для
 * `SerializeReader`) и `WriterBuilder` (для `InsertResourceWriter`/`UpdateResourceWriter`) по имени класса —
 * всегда, и для ресурса без зависимостей (у него конструктора нет). На экземпляре вызываются только методы двух
 * интерфейсов ниже; им и доступны зависимости. Один объект служит всем строкам и выполнениям: состояние между
 * вызовами он хранить не должен.
 *
 * Свою обработку данных ресурс объявляет интерфейсом — интерфейс и есть признак, что операция поддерживается:
 *  - `Resource\SerializeInterface` (чтение): `serialize(array $tuple): ?ResourceRecord` — ресурс сам собирает себя из
 *    строки запроса. `ReaderBuilder` ставит для такого ресурса `ManualSerializeReader` вместо
 *    `SerializeReader`. Так собирается ресурс, у которого тип или набор атрибутов зависит от строки, и любой свой
 *    формат значения. Колонки, нужные методу сверх колонок запрошенных атрибутов, ресурс называет в
 *    `getRequiredColumns()`;
 *  - `Resource\DeserializeInterface` (запись): `deserialize(array $attributes, array $references): array` — ресурс сам
 *    строит строку «колонка модели → значение» из данных операции. `WriterBuilder` даёт писателям такого ресурса
 *    `ManualResourceDeserializer` вместо `ResourceDeserializer`.
 *  - `Resource\InsertInterface` (вставка): `insert(InsertOperation $operation, array $link): array` — ресурс сам
 *    создаёт свою модель и возвращает ключи; движок строку не строит и INSERT не выполняет. `WritePlanner`
 *    ставит для такого ресурса узел `ManualInsertResourceNode`, `WriterBuilder` — `ManualInsertResourceWriter`
 *    вместо `InsertResourceWriter` с его таблицами. Требует `INSERT` в `getMethods()`;
 *  - `Resource\UpdateInterface` (изменение): `update(UpdateOperation $operation, array $link): array` и
 *    `Resource\DeleteInterface` (удаление): `delete(DeleteOperation $operation, array $link): array` — то же для
 *    ветвей `update` и `remove`: узлы `ManualUpdateResourceNode`, `ManualDeleteResourceNode`, исполнители
 *    `ManualUpdateResourceWriter`, `ManualDeleteResourceWriter`; пустые ключи — ресурса нет (404). Требуют `UPDATE`
 *    и `DELETE` в `getMethods()`. При полной замене связи на ресурс с `DeleteInterface` неназванных детей удаляет его
 *    `delete()`, по одному (`EntityManualReplaceWriter`).
 * Каждый интерфейс выключает общую обработку ресурса целиком (все атрибуты и связи по внешнему ключу — на методе),
 * поэтому реализовывать его «на всякий случай» нельзя. Метод `serialize()`, `deserialize()`, `insert()`, `update()` или
 * `delete()` без своего интерфейса никто не вызовет — `validate()` считает это ошибкой. Отдельных методов на атрибут
 * (`serialize<Атрибут>()`, `deserialize<Атрибут>()`) нет — они убраны.
 *
 * Составной атрибут (`column` — список колонок) по описанию не обрабатывается: чтобы его читать, ресурс обязан реализовать
 * `SerializeInterface`; чтобы писать — иметь свой код для каждой разрешённой в `getMethods()` операции записи:
 * `DeserializeInterface` (покрывает и вставку, и изменение), либо `InsertInterface` для `INSERT` и `UpdateInterface`
 * для `UPDATE` — ресурс тогда сам читает значение из операции (`AttributeValues::getArray()`) и раскладывает по
 * колонкам. Иначе атрибут объявляется `mode: self::READ`. Оба правила проверяет `validate()`; то же правило у парсера
 * записи: составное значение он принимает только у ресурса со своим кодом для этой операции (иначе 400).
 */
abstract class AbstractResource implements MetadataInterface
{

    /** Ресурс можно создавать: корень `POST` и новый ресурс `included` (`lid`) в документе `POST` или `PATCH` */
    public const int INSERT = 1;

    /** Ресурс можно изменять: корень `PATCH` и ребёнок `{id}` с ресурсом в `included` */
    public const int UPDATE = 2;

    /** Ресурс можно удалять: корень `DELETE` и удаление документом `PATCH` (`meta.op: remove`, замена связи) */
    public const int DELETE = 4;

    private const int KNOWN_METHODS = self::INSERT | self::UPDATE | self::DELETE;

    /** Операции, в которых атрибут или связь бывают обязательными (`required`): у DELETE документа нет */
    private const int REQUIRED_METHODS = self::INSERT | self::UPDATE;

    /** @var array<class-string, array<string, Relationship>> класс → имя связи → связь */
    private static array $relationship_maps = [];

    /** @var array<class-string, array<string, ResourceAttribute>> класс → имя атрибута → описание */
    private static array $attribute_maps = [];

    /**
     * JSON:API type ресурса. Метод абстрактный: его объявляет каждый ресурс. Пустая строка — ошибка `validate()`.
     */
    abstract public static function getType(): string;

    /**
     * Методы записи, разрешённые клиенту, — битовая маска `INSERT`, `UPDATE`, `DELETE`
     * (`return self::INSERT | self::UPDATE;`). Метод абстрактный: его объявляет каждый ресурс, ресурс «только
     * чтение» — явно, `return 0;`.
     * Проверка — `isMethodAllowed()`.
     */
    abstract public static function getMethods(): int;


    /**
     * Атрибуты ресурса: имя в API (строка, `'code'`; константы имени у атрибута нет) → описание
     * `Resource\ResourceAttribute`. Вызывается один раз на класс за процесс (`getAttribute()` и `getAttributeMap()`
     * хранят карту), поэтому результат не должен зависеть от состояния.
     *
     * По умолчанию атрибуты читаются из PHP-атрибутов `#[ResourceAttribute('имя', …)]` над классом ресурса
     * (Reflection), в порядке записи, и дополняются из колонки сущности — ресурс пишет только то, чего сущность не
     * знает (имя в API, колонку, `required`, `filter`, `sort`, `mode`). У атрибута над одной колонкой: `type` — тип
     * колонки, если свой не задан; `nullable` — как у колонки, если свой не задан (`nullable: false` запрещает
     * клиенту `null` и там, где в колонке NULL бывает); `constraint` — `PRIMARY`, если колонка — первичный ключ
     * модели. Составной атрибут, атрибут ресурса без модели и атрибут, чьей колонки в модели нет, остаются как
     * записаны (последнее — ошибка, её называет `validate()`).
     *
     * PHP-атрибуты класса PHP не наследует: у наследника ресурса без своих `#[ResourceAttribute]` берутся атрибуты
     * ближайшего предка, у которого они есть; свои строки заменяют список предка целиком, не дополняют его.
     *
     * Наследник может переопределить метод и вернуть массив сам (описание, которое собирается кодом) — тогда
     * описания берутся как записаны, из сущности ничего не дополняется, PHP-атрибуты над классом не читаются.
     *
     * @return array<string, ResourceAttribute>
     * @throws \LogicException если у PHP-атрибута нет имени или имя повторяется
     */
    public static function getAttributes(): array
    {
        $class = new \ReflectionClass(static::class);
        $reflections = $class->getAttributes(ResourceAttribute::class);
        while ($reflections === [] && ($class = $class->getParentClass()) !== false) {
            $reflections = $class->getAttributes(ResourceAttribute::class);
        }
        $model = $reflections !== [] && self::hasModel() ? ModelTree::build(static::class) : null;
        // первичный ключ модели; у источника с ошибкой описания его может не быть — это назовёт validate()
        $primary = null;
        $source = $model?->getRootDataSource();
        foreach ($source === null ? [] : $source::getColumns() as $column => $description) {
            if (($description['constraint'] ?? null) === self::PRIMARY) {
                $primary = $column;
                break;
            }
        }
        $attributes = [];
        foreach ($reflections as $reflection) {
            $attribute = $reflection->newInstance();
            $name = $attribute->name
                ?? throw new \LogicException(static::class . ': #[ResourceAttribute] requires the attribute name');
            if (isset($attributes[$name])) {
                throw new \LogicException(static::class . ": attribute {$name} is declared twice");
            }
            $column = $attribute->column ?? $name;
            $description = $attribute->isComposite() ? null : $model?->getColumnDescription($column);
            if ($description === null) {
                $attributes[$name] = $attribute;
                continue;
            }
            $constraint = $attribute->constraint;
            if ($column === $primary && ($description['constraint'] ?? null) === self::PRIMARY) {
                $constraint = self::PRIMARY;
            }
            $attributes[$name] = new ResourceAttribute(
                name: $name,
                column: $attribute->column,
                type: $attribute->type ?? $description['type'] ?? null,
                constraint: $constraint,
                nullable: $attribute->nullable ?? ($description['nullable'] ?? false) === true,
                mode: $attribute->mode,
                required: $attribute->required,
                filter: $attribute->filter,
                sort: $attribute->sort,
                class: $attribute->class,
            );
        }

        return $attributes;
    }

    /**
     * Описание атрибута с этим именем или null, если его нет (в том числе у связи по внешнему ключу: она не атрибут).
     */
    public static function getAttribute(string $name): ?ResourceAttribute
    {
        return static::getAttributeMap()[$name] ?? null;
    }

    /**
     * Карта атрибутов класса, собранная один раз за процесс: `getAttributes()` создаёт объекты при каждом вызове.
     *
     * @return array<string, ResourceAttribute>
     */
    public static function getAttributeMap(): array
    {
        return self::$attribute_maps[static::class] ??= static::getAttributes();
    }

    /**
     * Связи ресурса: имя связи в API (строка, `'domains'`; константы имени у связи нет) → связь. Вызывается один раз на
     * класс за процесс (`getRelationship()` кеширует карту).
     *
     * По умолчанию связей нет; наследник переопределяет метод и возвращает массив. PHP-атрибутами над классом
     * связи не описываются (в отличие от атрибутов, см. `getAttributes()`).
     *
     * @return array<string, Relationship>
     */
    public static function getRelationships(): array
    {
        return [];
    }

    /**
     * Связь с этим именем или null, если её нет.
     */
    public static function getRelationship(string $name): ?Relationship
    {
        self::$relationship_maps[static::class] ??= static::getRelationships();

        return self::$relationship_maps[static::class][$name] ?? null;
    }

    /**
     * Связь «к одному» по внешнему ключу в строке ресурса (см. `isForeignKey()`): `ManyToOne` (`certificate.provider`)
     * или `OneToOne`, если её ключ лежит у владельца. Идентификатор такой связи известен из своей строки, без `JOIN`,
     * поэтому она запрашивается в `fields`, как атрибут, и выводится в `relationships` без `include`.
     */
    public static function getForeignRelationship(string $name): OneToOne|ManyToOne|null
    {
        $relationship = static::getRelationship($name);

        return ($relationship instanceof OneToOne || $relationship instanceof ManyToOne)
            && self::isForeignKey($relationship) ? $relationship : null;
    }

    /**
     * Связь по внешнему ключу в строке этого ресурса: колонка ресурса в `relation` — не его первичный ключ,
     * а колонка цели — первичный ключ цели (`certificate.provider`: `[provider_id, id]`).
     */
    private static function isForeignKey(OneToOne|ManyToOne $relationship): bool
    {
        return $relationship->relation[0] !== static::getPrimaryKeyColumnName()
            && $relationship->relation[1] === $relationship->resource::getPrimaryKeyColumnName();
    }

    /**
     * Связи «к одному» по внешнему ключу ресурса (см. `getForeignRelationship()`).
     *
     * @return array<string, OneToOne|ManyToOne> имя → связь
     */
    public static function getForeignRelationships(): array
    {
        $result = [];
        foreach (array_keys(static::getRelationships()) as $name) {
            $foreign = static::getForeignRelationship((string) $name);
            if ($foreign !== null) {
                $result[(string) $name] = $foreign;
            }
        }

        return $result;
    }

    /**
     * Колонка первичного ключа.
     */
    public static function getPrimaryKeyColumnName(): string
    {
        $name = static::getPrimaryAttribute();

        return static::getAttribute($name)?->column ?? $name;
    }

    /**
     * Имя атрибута первичного ключа.
     */
    public static function getPrimaryAttribute(): string
    {
        foreach (static::getAttributeMap() as $name => $attribute) {
            if ($attribute->constraint === self::PRIMARY) {
                return $name;
            }
        }

        throw new \LogicException(static::class . ' has no PRIMARY attribute');
    }

    /**
     * Есть ли атрибут или связь по внешнему ключу ресурса с этим именем.
     *
     * Здесь и ниже «атрибут» — то, что можно назвать в `fields`: атрибут из `getAttributes()` или связь по внешнему
     * ключу ресурса (`getForeignRelationship()`), её колонка — колонка внешнего ключа, `type` — тип первичного ключа
     * цели.
     */
    public static function hasAttribute(string $name): bool
    {
        return static::getAttribute($name) !== null || static::getForeignRelationship($name) !== null;
    }

    /**
     * Что клиент получает, когда не прислал `fields` для ресурса: публичные атрибуты (`getPublicAttributes()`) без
     * тех, что объявлены `mode: … | self::OPTIONAL` — такие отдаются только по запросу. Связи по внешнему
     * ключу входят всегда: режима у связи нет. Назвать в `fields` клиент может любой публичный атрибут.
     *
     * @return list<string>
     */
    public static function getDefaultAttributes(): array
    {
        return array_values(array_filter(
            static::getPublicAttributes(),
            static fn(string $name): bool => ((static::getAttribute($name)?->mode ?? self::READ_WRITE) & self::OPTIONAL) === 0,
        ));
    }

    /**
     * Имена атрибутов, кроме первичного ключа, и связей по внешнему ключу ресурса: всё, что клиент может назвать
     * в `fields`. Набор по умолчанию (без `fields`) — `getDefaultAttributes()`. Атрибута «только запись» (`mode` без
     * `READ`) здесь нет: клиент его не получает ни по умолчанию, ни по имени (парсер запроса отвечает 400).
     *
     * @return list<string>
     */
    public static function getPublicAttributes(): array
    {
        $names = [];
        foreach (static::getAttributeMap() as $name => $attribute) {
            if ($attribute->constraint !== self::PRIMARY && $attribute->isReadable()) {
                $names[] = $name;
            }
        }
        foreach (array_keys(static::getForeignRelationships()) as $name) {
            $names[] = $name;
        }

        return $names;
    }

    /**
     * Колонки атрибута: одна у обычного атрибута и связи по внешнему ключу, все — у составного.
     *
     * @return list<string>
     */
    public static function getAttributeColumns(string $name): array
    {
        $attribute = static::getAttribute($name);
        if ($attribute === null) {
            return [self::getForeign($name)->relation[0]];
        }

        return $attribute->getColumns($name);
    }

    /**
     * `type` атрибута; null у составного без `type`.
     */
    public static function getAttributeType(string $name): ?string
    {
        $attribute = static::getAttribute($name);
        if ($attribute === null) {
            $resource = self::getForeign($name)->resource;

            return $resource::getAttributeType($resource::getPrimaryAttribute());
        }

        return $attribute->type;
    }

    /**
     * Атрибут, значение которого хранится в колонке (не составной): так параметр маршрута находит свой атрибут.
     */
    public static function getColumnAttribute(string $column): ?string
    {
        foreach (static::getAttributeMap() as $name => $attribute) {
            if (!$attribute->isComposite() && ($attribute->column ?? $name) === $column) {
                return $name;
            }
        }
        foreach (static::getForeignRelationships() as $name => $relationship) {
            if ($relationship->relation[0] === $column) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Колонка атрибута для фильтра.
     */
    public static function getFilterColumn(string $name): string
    {
        if (static::getAttribute($name)?->isComposite() ?? false) {
            throw new \LogicException(static::class . ": composite attribute {$name} can not be filtered");
        }

        return static::getAttributeColumns($name)[0];
    }

    /**
     * Операторы, которыми можно фильтровать атрибут (`filter` атрибута); пусто — фильтровать нельзя. Парсер
     * разрешает клиенту ровно этот список. По связи фильтровать нельзя: связь описывает только отношение ресурсов
     * (`Resource\Relationship`), своего фильтра у неё нет — и у связи по внешнему ключу тоже, хотя в `fields` она
     * называется наравне с атрибутом.
     *
     * @return list<Operator>
     */
    public static function getFilterOperators(string $name): array
    {
        $attribute = static::getAttribute($name);

        // По атрибуту «только запись» не фильтруют, даже если ресурс объявил фильтр (ошибка `validate()`):
        // иначе значение, которое нельзя прочитать, подбиралось бы запросами
        if ($attribute === null || !$attribute->isReadable() || static::getAttributeType($name) === self::JSON) {
            return [];
        }

        return $attribute->filter;
    }

    /**
     * Можно ли сортировать по атрибуту (`sort` атрибута). По связи сортировать нельзя (см. `getFilterOperators()`).
     */
    public static function isSortable(string $name): bool
    {
        $attribute = static::getAttribute($name);

        // Как и фильтр: по атрибуту «только запись» не сортируют
        return $attribute !== null && $attribute->isReadable() && $attribute->sort
            && static::getAttributeType($name) !== self::JSON;
    }

    /**
     * Колонка внешнего ключа связи по внешнему ключу ресурса; null, если такой связи нет.
     */
    public static function getForeignColumn(string $name): ?string
    {
        return static::getForeignRelationship($name)?->relation[0];
    }

    private static function getForeign(string $name): OneToOne|ManyToOne
    {
        return static::getForeignRelationship($name)
            ?? throw new \InvalidArgumentException(static::class . ": unknown attribute {$name}");
    }

    /**
     * Колонки модели, которые ресурсу нужны в строке запроса сверх колонок атрибутов `fields`. Запрос плана выбирает
     * только первичный ключ, колонки атрибутов `fields` и ключи соединений; колонку, которой нет ни у одного
     * запрошенного атрибута, он не выберет, а `LEFT JOIN` её таблицы отбросит. Ресурс, чьей сериализации такая
     * колонка нужна (например, внутренняя колонка, по которой выбирается вид ресурса), переопределяет этот метод.
     *
     * Вызывает `Plan\Select\EntityScanNodeDraft::withSelect()` на шаге `sql` — один раз на ресурс запроса, с `fields`
     * узла плана: ресурс сам решает по запрошенным полям, что ему нужно. Метод — код, а не константа, поэтому
     * список колонок известен только после вызова; он должен зависеть только от `$fields` (план строится один раз
     * и выполняется много раз).
     *
     * Что получает колонка из результата: место в списке колонок запроса (`<алиас>_<колонка>`), в карте
     * `EntityScanNode::columns` ресурса (`columns`) и подключённую таблицу в FROM. Атрибутом она не становится:
     * сам `SerializeReader` её не выводит, в `fields`, фильтрах и сортировке клиента её нет. Читает её свой
     * `serialize()` ресурса (ручная сериализация): он получает её в `$tuple` под именем колонки модели. В теле CTE
     * цепочки предков её нет.
     *
     * Не проверяется заранее: колонка, которой нет в модели ресурса, — `LogicException` при построении запроса
     * (а не в `validate()`: метод зависит от `$fields`). Повторы и колонки, уже выбранные по `fields`, не мешают.
     *
     * @param list<string> $fields запрошенные атрибуты и связи по внешнему ключу (имена в API), как в узле плана
     * @return list<string> колонки модели ресурса
     */
    public static function getRequiredColumns(array $fields): array
    {
        return [];
    }

    /**
     * Колонки ресурса, которые нужны от модели данных: первичный ключ, колонки атрибутов `fields`, колонки
     * `getRequiredColumns()` и `extra`.
     *
     * @param list<string> $fields атрибуты и связи по внешнему ключу (имена в API)
     * @param list<string> $extra  другие колонки ресурса
     * @return list<string>
     */
    public static function getColumnsOf(array $fields, array $extra = []): array
    {
        $columns = [static::getPrimaryKeyColumnName()];
        foreach ($fields as $name) {
            array_push($columns, ...static::getAttributeColumns($name));
        }

        return array_values(array_unique([...$columns, ...static::getRequiredColumns($fields), ...$extra]));
    }

    /**
     * Разрешён ли клиенту метод записи `$method` (`self::INSERT`, `self::UPDATE` или `self::DELETE`): бит в `getMethods()`.
     *
     * Без бита `INSERT` ресурс создать нельзя — ни корнем документа, ни новым ребёнком по `lid`; без `UPDATE` — изменить
     * (корень PATCH, даже если меняются только его связи, и ребёнок `{id}` + ресурс в `included`; изменение связи по
     * внешнему ключу — изменение владельца, цель не трогается); без `DELETE` — удалить (корень `DELETE /…/{id}` и
     * цель связи по владению, когда документ PATCH может удалить её ресурсы: `meta.op: remove`, полная замена
     * to-many, замена to-one через `lid` или `null` — по форме документа, а не по данным). Отказ —
     * `Parser\Write\WriteDocumentParser`, 403 до первого запроса в базу; планировщики и `InsertResourceWriter`
     * бросают `LogicException`.
     *
     * Сослаться на существующую запись `{type, id}` и назвать ребёнка `{id}` без ресурса в `included`
     * (`KeepOperation`) можно при любой маске. Читать можно любой ресурс. Потомков удаляемого ресурса удаляет база
     * (`ON DELETE CASCADE`), их маска не проверяется.
     *
     * Маска говорит, что клиенту разрешено в принципе; права пользователя и ограничения точки входа — дело будущей
     * схемы ограничений (она только сужает). У сущностей таких флагов нет: запрет писать отдельную колонку — `mode`
     * READ атрибута. Как ресурс пишется — своим кодом или движком, — маска не определяет: это объявляют интерфейсы
     * (`Resource\DeserializeInterface`, `Resource\InsertInterface`, `Resource\UpdateInterface`,
     * `Resource\DeleteInterface`).
     */
    public static function isMethodAllowed(int $method): bool
    {
        return (static::getMethods() & $method) !== 0;
    }

    /**
     * Проверяет описание класса ресурса. Вызывается в тестах, а не в запросах.
     *
     * @throws \LogicException со списком всех найденных ошибок
     */
    public static function validate(): void
    {
        $errors = [];
        $class = new \ReflectionClass(static::class);

        if (static::getType() === '') {
            $errors[] = 'getType() must return a non-empty string';
        }

        if (static::getMethods() < 0 || (static::getMethods() & ~self::KNOWN_METHODS) !== 0) {
            $errors[] = 'getMethods() must return a mask of INSERT, UPDATE and DELETE';
        }

        $primary = [];
        // описание пишет человек: проверяется и то, что обещает тип возврата
        /** @var array<array-key, mixed> $attributes */
        $attributes = static::getAttributes();
        foreach ($attributes as $name => $attribute) {
            $location = "attribute {$name}";
            if (!$attribute instanceof ResourceAttribute) {
                $errors[] = "{$location}: expected " . ResourceAttribute::class . ', got ' . get_debug_type($attribute);
                continue;
            }
            if ($attribute->name !== null && $attribute->name !== $name) {
                $errors[] = "{$location}: name {$attribute->name} does not match the key";
            }
            $composite = $attribute->isComposite();
            if ($composite && array_filter($attribute->columns, static fn(mixed $column): bool => !\is_string($column)) !== []) {
                $errors[] = "{$location}: column must be a column name or a list of column names";
            }
            if ($attribute->type === null && !$composite) {
                $errors[] = "{$location}: type is required";
            }
            if ($attribute->type !== null && !\in_array($attribute->type, self::TYPES, true)) {
                $errors[] = "{$location}: unknown type {$attribute->type}";
            }
            // Режим атрибута — маска READ, WRITE и OPTIONAL; FIXED бывает только у колонки сущности. WRITE без READ —
            // атрибут «только запись» (пароль): клиент его присылает, но не получает
            $mode = $attribute->mode;
            if ($mode <= 0 || ($mode & ~self::ATTRIBUTE_MODES) !== 0) {
                $errors[] = "{$location}: mode must be a mask of READ, WRITE and OPTIONAL";
                $mode = self::READ_WRITE;
            } elseif (($mode & self::READ_WRITE) === 0) {
                $errors[] = "{$location}: mode must have READ or WRITE";
            } elseif (($mode & self::READ) === 0) {
                // Всё, что относится к чтению, атрибуту «только запись» не объявляется
                if (($mode & self::OPTIONAL) !== 0) {
                    $errors[] = "{$location}: a write-only attribute can not be OPTIONAL";
                }
                if ($attribute->constraint === self::PRIMARY) {
                    $errors[] = "{$location}: PRIMARY attribute must have READ";
                }
                if ($attribute->filter !== [] || $attribute->sort) {
                    $errors[] = "{$location}: a write-only attribute can not be filtered or sorted";
                }
            }
            // id отдаётся всегда: первичный ключ не бывает «только по запросу»
            if (($mode & self::OPTIONAL) !== 0 && $attribute->constraint === self::PRIMARY) {
                $errors[] = "{$location}: PRIMARY attribute can not be OPTIONAL";
            }
            // Постоянную колонку сущности (FIXED) пишет движок, клиент её не меняет
            if (($mode & self::WRITE) !== 0 && $attribute->column !== null
                    && (self::getModelTree()?->isFixedColumn($attribute->column) ?? false)) {
                $errors[] = "{$location}: column {$attribute->column} is FIXED, declare mode: self::READ";
            }
            // Обязательный атрибут клиент должен прислать: без WRITE парсер его не примет, а id клиент не присылает
            if ($attribute->required !== 0) {
                array_push($errors, ...self::getRequiredErrors($location, $attribute->required));
                if (($mode & self::WRITE) === 0) {
                    $errors[] = "{$location}: a required attribute must have WRITE";
                }
                if ($attribute->constraint === self::PRIMARY) {
                    $errors[] = "{$location}: PRIMARY attribute can not be required";
                }
            }
            array_push($errors, ...self::getSearchErrors($location, $attribute->filter, $attribute->sort, $composite));
            // Класс значения атрибута (`class`): его конструктор должен подходить атрибуту
            if (self::getModelTree()?->getErrors() === []) {
                foreach (AttributeObjectBuilder::getDescriptionErrors(resource: static::class, name: $name) as $error) {
                    $errors[] = "{$location}: {$error}";
                }
            }
            // Значение JSON не сравнить и не упорядочить; id из него не сделать
            if ($attribute->type === self::JSON) {
                if ($attribute->filter !== [] || $attribute->sort) {
                    $errors[] = "{$location}: a JSON attribute can not be filtered or sorted";
                }
                if ($attribute->constraint === self::PRIMARY) {
                    $errors[] = "{$location}: a JSON attribute can not be PRIMARY";
                }
            }

            $constraint = $attribute->constraint;
            // JSON:API: type и id — члены идентификатора ресурса, атрибут или связь так называться не могут
            if ($name === 'type' || ($name === 'id' && $constraint !== self::PRIMARY)) {
                $errors[] = "{$location}: name {$name} is reserved by JSON:API";
            }
            if ($constraint === self::FOREIGN) {
                $errors[] = "{$location}: FOREIGN is not an attribute constraint, declare a ManyToOne in getRelationships()";
            } elseif ($constraint !== null && $constraint !== self::PRIMARY) {
                $errors[] = "{$location}: unknown constraint {$constraint}";
            }
            if ($constraint === self::PRIMARY) {
                $primary[] = $name;
                if ($composite) {
                    $errors[] = "{$location}: PRIMARY can not be composite";
                }
            }
            // По описанию составной атрибут не собрать и не записать: это делают только методы самого ресурса
            // (собирать атрибут «только запись» не нужно)
            if ($composite && ($mode & self::READ) !== 0 && !$class->implementsInterface(SerializeInterface::class)) {
                $errors[] = "{$location}: composite attribute requires " . SerializeInterface::class;
            }
            // Записать его может DeserializeInterface (обе операции) либо метод самой операции — как у парсера записи
            if ($composite && ($mode & self::WRITE) !== 0
                    && !$class->implementsInterface(DeserializeInterface::class)) {
                $missing = [];
                if (static::isMethodAllowed(self::INSERT) && !$class->implementsInterface(InsertInterface::class)) {
                    $missing[] = InsertInterface::class . ' for INSERT';
                }
                if (static::isMethodAllowed(self::UPDATE) && !$class->implementsInterface(UpdateInterface::class)) {
                    $missing[] = UpdateInterface::class . ' for UPDATE';
                }
                if ($missing !== []) {
                    $errors[] = "{$location}: composite attribute can not be written, declare mode: self::READ or "
                        . 'implement ' . DeserializeInterface::class . ' (or ' . implode(' and ', $missing) . ')';
                }
            }
        }

        if (\count($primary) !== 1) {
            $errors[] = 'exactly one PRIMARY attribute is required, found ' . \count($primary);
        }

        // Методы ручной обработки вызываются только через свой интерфейс: без него метод молча не сработает
        $manual = [
            'serialize' => SerializeInterface::class,
            'deserialize' => DeserializeInterface::class,
            'insert' => InsertInterface::class,
            'update' => UpdateInterface::class,
            'delete' => DeleteInterface::class,
        ];
        foreach ($manual as $method => $interface) {
            if ($class->hasMethod($method) && !$class->implementsInterface($interface)) {
                $errors[] = "method {$method}() is never called: implement {$interface}";
            }
        }
        // Своя запись без разрешённого метода: метод ресурса есть, а парсер до него не допустит
        $required = [
            InsertInterface::class => [self::INSERT, 'INSERT'],
            UpdateInterface::class => [self::UPDATE, 'UPDATE'],
            DeleteInterface::class => [self::DELETE, 'DELETE'],
        ];
        foreach ($required as $interface => [$method, $name]) {
            if ($class->implementsInterface($interface) && !static::isMethodAllowed($method)) {
                $errors[] = "{$interface} requires {$name} in getMethods()";
            }
        }

        self::validateRelationships($errors);

        if (self::hasModel()) {
            array_push($errors, ...self::validateModel());
        }

        if ($errors !== []) {
            throw new \LogicException(static::class . ":\n- " . implode("\n- ", $errors));
        }
    }

    /**
     * Проверяет маску `required` атрибута или связи: непустая, только `INSERT` и `UPDATE`, и только те операции,
     * которые ресурсу разрешены (`getMethods()`) — иначе правило никогда не сработает.
     *
     * @return list<string>
     */
    private static function getRequiredErrors(string $location, mixed $required): array
    {
        if (!\is_int($required) || $required <= 0 || ($required & ~self::REQUIRED_METHODS) !== 0) {
            return ["{$location}: required must be a mask of INSERT and UPDATE"];
        }
        if (($required & ~static::getMethods()) !== 0) {
            return ["{$location}: required names a method that getMethods() does not allow"];
        }

        return [];
    }

    /**
     * Проверяет `filter` и `sort` атрибута.
     *
     * @return list<string>
     */
    private static function getSearchErrors(string $location, array $filter, bool $sort, bool $composite): array
    {
        $errors = [];
        if (!array_is_list($filter)
                || array_filter($filter, static fn(mixed $filter_operator): bool => !$filter_operator instanceof Operator) !== []) {
            $errors[] = "{$location}: filter must be a list of " . Operator::class . ' cases';
        }
        if ($composite && ($filter !== [] || $sort)) {
            $errors[] = "{$location}: composite attribute can not be filtered or sorted";
        }

        return $errors;
    }

    /**
     * Проверяет `getRelationships()`: имена, цели, колонки `relation` (обе `INT`), уникальность цели у `OneToOne`.
     *
     * @param list<string> $errors
     * @return list<string> имена связей
     */
    private static function validateRelationships(array &$errors): array
    {
        $names = [];
        // описание пишет человек: проверяется и то, что обещает тип возврата
        /** @var array<array-key, mixed> $relationships */
        $relationships = static::getRelationships();
        foreach ($relationships as $name => $relationship) {
            if (!\is_string($name)) {
                $errors[] = "getRelationships()[{$name}]: key must be the relationship name";
                continue;
            }
            if (!$relationship instanceof Relationship) {
                $errors[] = "getRelationships()[{$name}]: expected " . Relationship::class . ', got '
                    . get_debug_type($relationship);
                continue;
            }
            $location = "relationship {$name}";
            if ($name === '' || $name === 'type' || $name === 'id') {
                $errors[] = "{$location}: name must be non-empty and not reserved by JSON:API";
            }
            if (static::getAttribute($name) !== null) {
                $errors[] = "{$location}: an attribute has the same name";
            }
            $names[] = $name;

            $target = $relationship->resource;
            if (!is_subclass_of($target, self::class)) {
                $errors[] = "{$location}: resource {$target} is not a subclass of " . self::class;
                continue;
            }
            $relation = $relationship->relation;
            if (\count($relation) !== 2) {
                $errors[] = "{$location}: relation must be [own column, column of {$target}]";
                continue;
            }
            [$own_column, $target_column] = $relation;
            if ($relationship->required !== 0) {
                array_push($errors, ...self::getRequiredErrors($location, $relationship->required));
                // Обязательной бывает только связь, которую клиент пишет через этот ресурс
                if (!self::isWritableRelationship($relationship)) {
                    $errors[] = "{$location}: only a foreign key relationship or an owned OneToMany/OneToOne can be required";
                }
            }
            // ключи связей сравнивает PHP: только у int порядок и равенство те же, что в PostgreSQL
            $own_column_type = self::getColumnType(static::class, $own_column, $location, $errors);
            if ($own_column_type !== null && $own_column_type !== self::INT) {
                $errors[] = "{$location}: column {$own_column} must be INT, got {$own_column_type}";
            }
            $target_column_type = self::getColumnType($target, $target_column, $location, $errors);
            if ($target_column_type !== null && $target_column_type !== self::INT) {
                $errors[] = "{$location}: column {$target_column} of {$target} must be INT, got {$target_column_type}";
            }
            // Постоянная колонка (FIXED) одинакова у всех строк сущности: связь на неё опираться не может
            if (self::getModelTree()?->isFixedColumn($own_column) ?? false) {
                $errors[] = "{$location}: column {$own_column} is FIXED and can not be a relationship key";
            }
            if (is_subclass_of($target, self::class) && ($target::getModelTree()?->isFixedColumn($target_column) ?? false)) {
                $errors[] = "{$location}: column {$target_column} of {$target} is FIXED and can not be a relationship key";
            }
            if ($relationship instanceof OneToOne && !self::isUniqueColumn($target, $target_column)) {
                $errors[] = "{$location}: column {$target_column} must be the primary key or a unique column of {$target}"
                    . ' (OneToOne)';
            }
        }

        return $names;
    }

    /**
     * Связь пишется через этот ресурс: по внешнему ключу в его строке или по владению — `OneToMany`/`OneToOne` от
     * его первичного ключа (то же условие, что у `Parser\Write\WriteDocumentParser`).
     */
    private static function isWritableRelationship(Relationship $relationship): bool
    {
        try {
            $primary = static::getPrimaryKeyColumnName();
        } catch (\LogicException) {
            // первичного ключа нет: об этом validate() сообщает отдельно
            return true;
        }
        if (($relationship instanceof OneToOne || $relationship instanceof ManyToOne) && self::isForeignKey($relationship)) {
            return true;
        }

        return ($relationship instanceof OneToMany || $relationship instanceof OneToOne)
            && $relationship->relation[0] === $primary;
    }

    /**
     * `type` колонки ресурса: из атрибута с этой колонкой или из сущности модели. Отсутствующую в модели колонку
     * записывает в ошибки.
     *
     * @param class-string<self> $resource
     * @param list<string>       $errors
     */
    private static function getColumnType(string $resource, string $column, string $location, array &$errors): ?string
    {
        $tree = $resource::getModelTree();
        if ($tree !== null && !$tree->hasColumn($column)) {
            $errors[] = "{$location}: column {$column} is missing in the model of {$resource}";

            return null;
        }
        foreach ($resource::getAttributeMap() as $name => $attribute) {
            if (!$attribute->isComposite() && ($attribute->column ?? $name) === $column) {
                return $attribute->type;
            }
        }

        return $tree?->getColumnType($column);
    }

    /**
     * Уникальна ли колонка в строках ресурса: его первичный ключ или уникальная колонка основной таблицы модели.
     * Ресурс без `getModel()` проверяется только по первичному ключу.
     *
     * @param class-string<self> $resource
     */
    private static function isUniqueColumn(string $resource, string $column): bool
    {
        try {
            if ($column === $resource::getPrimaryKeyColumnName()) {
                return true;
            }
        } catch (\LogicException) {
            return true; // отсутствие PRIMARY — ошибка самого ресурса
        }

        return $resource::getModelTree()?->isUnique($column) ?? false;
    }

    /**
     * Разобранная модель ресурса (без кеша, ошибки — в `getErrors()`); null у ресурса без `getModel()`.
     */
    private static function getModelTree(): ?ModelTree
    {
        if (!self::hasModel()) {
            return null;
        }

        return ModelTree::build(static::class);
    }

    /**
     * Ресурс описан моделью данных: объявляет `static getModel(): Join|string`.
     * Тогда `validate()` проверяет модель, а колонки и уникальность берутся из неё.
     */
    private static function hasModel(): bool
    {
        return method_exists(static::class, 'getModel');
    }

    /**
     * @return list<string>
     */
    private static function validateModel(): array
    {
        $tree = ModelTree::build(static::class);
        $errors = $tree->getErrors();

        foreach (array_keys(static::getAttributes()) as $name) {
            foreach (static::getAttributeColumns($name) as $column) {
                if (!$tree->hasColumn($column)) {
                    $errors[] = "model: column {$column} of attribute {$name} is missing";
                }
            }
        }
        // Сущность без первичного ключа (связка) годится только для чтения и для своей записи ресурса: движку ключ
        // нужен, чтобы упорядочить вставку таблиц модели и вернуть ключ вставленной строки
        $class = new \ReflectionClass(static::class);
        $is_written_by_engine = (static::isMethodAllowed(self::INSERT) && !$class->implementsInterface(InsertInterface::class))
            || (static::isMethodAllowed(self::UPDATE) && !$class->implementsInterface(UpdateInterface::class));
        if ($is_written_by_engine) {
            foreach (\array_slice($tree->getDataSources(), 1) as $source) {
                if (!$source::isPrimaryKeyDeclared()) {
                    $errors[] = "model: {$source} has no PRIMARY column and can not be written by the engine, implement "
                        . InsertInterface::class . ' and ' . UpdateInterface::class . ' or make the resource read-only';
                }
            }
        }
        $root = $tree->getRootDataSource();
        try {
            $primary = static::getPrimaryKeyColumnName();
            if ($root !== null && ($tree->getColumnTable($primary) !== 0 || !$root::isUnique($primary))) {
                $errors[] = 'model: primary key must be a PRIMARY or unique column of the main table';
            }
        } catch (\LogicException) {
            // отсутствие PRIMARY уже в списке ошибок
        }

        return $errors;
    }

    /**
     * Все колонки модели ресурса; null — у ресурса нет `getModel()`, колонки неизвестны.
     *
     * @return list<string>|null
     */
    public static function getKnownColumns(): ?array
    {
        if (!self::hasModel()) {
            return null;
        }

        return ModelTree::of(static::class)->getColumns();
    }
}
