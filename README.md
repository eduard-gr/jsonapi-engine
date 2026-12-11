# JSON:API Engine

PHP-библиотека, реализующая JSON API.

Библиотека принимает запрос в формате [JSON:API](https://jsonapi.org/) и описание ресурсов, строит по ним план выполнения и собирает ответ в формате JSON:API.

## Поддерживаемые операции

Все четыре операции проходят свой путь целиком: чтение — от запроса до SQL и документа, запись — от документа до вызова методов ресурсов, которые и пишут в базу. Готовой точки входа у библиотеки пока нет: шаги соединяет вызывающий код (см. [Использование](#использование)).

| Операция | Запрос | Что работает | Чего нет |
|---|---|---|---|
| `select` | `GET` | `include` любой глубины, `fields`, `filter`, `sort` → план с SQL → документ JSON:API; чужие источники данных (не таблица); один ресурс по адресу и чтение под родителем маршрута | пагинации; разбора строки маршрута |
| `insert` | `POST` | один ресурс или список; новые связанные ресурсы в `included` по `lid`; вложенный маршрут (`POST /certificates/1/domains`); обязательные атрибуты и связи (`required`); строки пишет метод `insert()` ресурса | связи «многие ко многим» |
| `update` | `PATCH` | атрибуты и связи по внешнему ключу; связи по владению: добавить, изменить, удалить ребёнка — список связи to-many всегда её полный состав; строки пишет метод `update()` ресурса, ребёнка удаляет `delete()` его ресурса | переноса ребёнка к другому родителю; `PUT` |
| `delete` | `DELETE` | вызов метода `delete()` ресурса: что и как удалить (в том числе «мягко»), решает он; зависимое удаляет он или каскад базы | удаления запросом библиотеки |

Общее для записи (`insert`, `update`, `delete`) — один конвейер, см. [Запись](#запись-insert-update-delete):

- **В базу пишет ресурс, а не библиотека.** `INSERT`, `UPDATE` и `DELETE` библиотека не генерирует: она разбирает документ, строит план и в нужном порядке вызывает методы ресурсов `insert()`, `update()`, `delete()` (`Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface`), а те — сервисы и репозитории приложения, где живёт бизнес-логика. Свои запросы библиотеки при записи — только чтение (проверки).
- **Разрешения** — те же интерфейсы: ресурс, который реализует интерфейс операции, можно создавать, изменять или удалять; без интерфейса — 403. Ресурс без всех трёх только читается. Читать можно любой ресурс.
- **Весь документ проверяется до первого запроса** в базу; ошибки клиента — 400, 403, 404, 409 с указанием места в документе.
- **Чего нет**: ответа (`201`, `204`) и контроллера; транзакцию открывает вызывающий; значения атрибутов парсер не проверяет (кроме [класса значения](#класс-значения)) — их читает и проверяет метод ресурса.

Проверено на SQLite; целевая СУБД — PostgreSQL, против неё пока ничего не проверяется.

## Состояние

Путь запроса собран целиком: URL → дерево запроса → план с SQL → дерево читателей → документ JSON:API (см. [Как это работает](#как-это-работает)).

| Часть | Где | Состояние |
|---|---|---|
| Описание данных: сущности и модели, ресурсы | `src/Model/`, `src/AbstractResource.php`, `src/Resource/` | готово |
| Схема адреса: пути и идентификаторы адреса | `src/Schema/`, `Parser\QuerySchemaChecker` | готово для связей; `fields`, фильтры и сортировку адрес не ограничивает |
| 1. Парсер: запрос → дерево запроса | `src/Parser/` | готово |
| 2. Планировщик: дерево запроса → узлы плана, шаги | `src/Plan/`, `src/Plan/Select/` | готово |
| 3. SQL плана (pg_builder) | `Plan\Select\EntityScanNodeDraft::withSelect()`, `Plan\Select\BuildSqlPass` | список колонок, FROM/ON, WHERE из фильтров, ORDER BY, цепочка предков (CTE + `IN`); адрес — схемой в `SelectPlanner::plan()` |
| 4. Сборка дерева читателей по плану | `src/Executor/Select/ReaderBuilder.php` | готово |
| 5. Выполнение (читатели по модели Volcano), сериализация | `src/Executor/Select/` | готово |
| 6. Документ JSON:API | `src/Document/` | готово |
| Чужие источники данных (не таблица: файл, сервис) — чтение | `Model\ForeignDataSource`, `Model\SelectForeignDataInterface`, `Plan\Select\ForeignDataScanNode`, `Executor\Select\ForeignDataScanReader` | готово; нет связи 1-1 у ресурса внутри общей строки. Запись — методами ресурса над источником, как у любого ресурса |
| Условие сущности (`getCondition()`): несколько видов записей в одной таблице, мягкое удаление | `Model\DatabaseEntitySource`, `Model\ModelTree` | готово для чтения и запросов-проверок записи; в `WHERE` изменения и удаления условие ставит метод ресурса |
| Точка входа библиотеки, транзакция, пагинация | — | нет; весь путь собирает контроллер примера `example/Controller/CertificatesController` |
| Запись (`POST`, `PATCH`, `DELETE`): документ → дерево операций → план → дерево исполнителей | `Parser\Write\`, `Plan\Write\` (+ `Plan\Insert\`, `Update\`, `Delete\`), `Executor\Write\` (+ `Executor\Insert\`, `Update\`, `Delete\`), `Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface` | парсер, планировщик и исполнители готовы; в базу пишут методы ресурсов; нет ответа и контроллера, целей внешних ключей, многих-ко-многим |

Проверено на SQLite и PDO (`example/db`): документ по плану для запроса примера совпадает с эталоном `test/Fixture/document.json`. Целевая СУБД — PostgreSQL; против неё пока ничего не проверяется.

## Зависимости

| Зависимость | Назначение |
|-------------|------------|
| PHP 8.5+ | clone with в узлах плана |
| `ext-ds` ^2.0 | `Ds\Map`, `Ds\Set` в реестре ресурсов, документе и хеш-соединении. |
| `ext-pdo` | Узел `EntityScanReader` выполняет SQL через PDO (пример — SQLite). |
| [`sad_spirit/pg_builder`](https://github.com/sad-spirit/pg-builder) `^3.3` | Строит SQL плана для PostgreSQL. |
| [`psr/container`](https://www.php-fig.org/psr/psr-11/) `^2.0` | Контейнер зависимостей приложения (PSR-11): сборщики `ReaderBuilder` и `WriterBuilder` получают `ContainerInterface` и берут из него объекты клиентских классов по имени класса — в первую очередь ресурсы (см. [Сериализация](#сериализация)). Сам контейнер библиотека не поставляет; в примерах и тестах — `Example\Container\ArrayContainer`. |

Psalm знает только ext-ds 1.x (в 2.0 нет интерфейса `Ds\Sequence`), поэтому классы 2.0 описаны заглушкой `stubs/ds.phpstub`, подключённой в `psalm.xml`.

## База данных примера

Все примеры ниже — на тестовой базе `example/db` (SQLite, `schema.sql`, данные создаёт `seed.php` детерминированно):

```sql
CREATE TABLE providers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(128) NOT NULL UNIQUE,
    website VARCHAR(255),
    created_at TIMESTAMP NOT NULL
);

CREATE TABLE certificates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider_id INT NOT NULL REFERENCES providers (id),
    code VARCHAR(64) NOT NULL UNIQUE,
    nominal DECIMAL(10, 2) NOT NULL,
    currency VARCHAR(3) NOT NULL DEFAULT 'RUB',
    status VARCHAR(32) NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP NOT NULL
);

-- 1:1 с сертификатом, есть всегда
CREATE TABLE certificate_details (
    certificate_id INT PRIMARY KEY REFERENCES certificates (id),
    buyer_email VARCHAR(255) NOT NULL,
    recipient_name VARCHAR(128),
    recipient_email VARCHAR(255),
    greeting_text TEXT,
    design_template_id INT
);

-- 1:1 с деталями, может отсутствовать
CREATE TABLE certificate_delivery_meta (
    certificate_id INT PRIMARY KEY REFERENCES certificate_details (certificate_id),
    delivery_channel VARCHAR(32) NOT NULL,
    is_sent BOOLEAN NOT NULL DEFAULT FALSE,
    sent_at TIMESTAMP,
    external_provider_id VARCHAR(128),
    delivery_error_log TEXT
);

-- 1:N от сертификата
CREATE TABLE domains (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    certificate_id INT NOT NULL REFERENCES certificates (id),
    domain_name VARCHAR(255) NOT NULL UNIQUE,
    is_primary BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP NOT NULL
);

-- 1:1 с доменом
CREATE TABLE domain_configs (
    domain_id INT PRIMARY KEY REFERENCES domains (id),
    auto_renew BOOLEAN NOT NULL DEFAULT TRUE,
    dns_provider VARCHAR(64),
    ssl_redirect_enabled BOOLEAN DEFAULT TRUE,
    custom_nginx_config TEXT
);

-- 1:N от домена, может не быть ни одной
CREATE TABLE domain_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INT NOT NULL REFERENCES domains (id),
    log_level VARCHAR(16) NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL
);
```

Над ней описаны ресурсы (`example/Resource/`); endpoint `GET /certificates` отдаёт корневой ресурс `CertificateResource`:

```
certificate ──provider──► provider         (к одному, внешний ключ certificates.provider_id)
            ──detail────► detail           (к одному, certificate_details)
            ──delivery──► delivery         (к одному, certificate_delivery_meta, может не быть)
            ──domains───► domain ──logs──► log   (ко многим, ко многим)
```

У `domain_configs` есть сущность, но нет ресурса.

## Как это работает

По запросу клиента и корневому ресурсу endpoint'а библиотека строит план. План — неизменяемое дерево узлов с SQL-запросами. По плану на каждое выполнение собирается дерево читателей: SQL-запросы и операторы передают друг другу строки и ресурсы, а документ JSON:API получается обходом результата.

Связи «к одному» читаются тем же SQL-запросом, что и их родитель (`LEFT JOIN`): из одной строки строится несколько ресурсов. Связь «ко многим» через `JOIN` дала бы декартово произведение, поэтому она читается отдельным SQL-запросом, а дети привязываются к родителям в PHP по ключу связи. Ключи родителей из запроса в запрос не передаются: дочерний запрос повторяет условия родителя сам (см. [Цепочка предков](#цепочка-предков)).

```
GET /certificates?include=…&fields[…]=…&filter[…]=…&sort=…   + корневой ресурс (CertificateResource)
        │
        ▼
1. Парсинг и валидация   QueryRequest                    ──►  параметры запроса (объект)
                         QueryParser::parse()            ──►  дерево запроса (массив)
        │                                                      ошибки клиента: 400 / 404
        ▼
2. Планирование          SelectPlanner: fromTree()         ──►  узлы плана (src/Plan/Select)
                         шаги separate → lift → order → close → merge
        │
        ▼
3. SQL                   шаг sql: BuildSqlPass             ──►  EntityScanNodeDraft → EntityScanNode: Select, parameters, columns
                         → EntityScanNodeDraft::withSelect()
        │
        ▼
4. Сборка исполнителя    ReaderBuilder                   ──►  дерево читателей (src/Executor/Select) + ResourceRegistry
        │
        ▼
5. Выполнение            перебор корня (Volcano)           ──►  поток ResourceRecord, связи записаны
        │
        ▼
6. Документ              json_encode(Document)             ──►  {"data": […], "included": […]}
```

Весь путь собран в контроллере примера `example/Controller/CertificatesController`: `get($query)` возвращает `Document`, `plan($query)` — план после шага 3. `php example/certificates.php [URL]` печатает план и SQL, с `--document` — документ. Для запроса по умолчанию `include=provider,detail,delivery,domains.logs` документ совпадает с эталоном `test/Fixture/document.json` (`PlanTreeTest`).

Ошибки разделены по месту: ошибки клиента возникают только в парсере (`InvalidQueryException` — 400, `ResourceNotFoundException` — 404). Всё, что идёт после него, получает проверенное дерево, и несоответствие там — `LogicException`: ошибка кода, а не запроса.

Запись (`POST`, `PATCH`, `DELETE`) устроена так же, но в обратную сторону: данные идут не снизу вверх к документу, а сверху вниз к таблицам (push вместо pull), и тоже через неизменяемый план и дерево исполнителей на одно выполнение — см. [Запись](#запись-insert-update-delete):

```
POST | PATCH | DELETE  + документ JSON:API + ресурс точки входа (+ id из маршрута)
        │
        ▼
1. Разбор и валидация    Insert/Update/DeleteDocumentParser ──►  дерево операций (Insert/Update/Keep/DeleteOperation)
        │                parse()                                ошибки клиента: 400 / 403 / 409
        ▼
2. Планирование          WritePlanner                      ──►  узлы плана (src/Plan/Write, Insert, Update, Delete)
        │
        ▼
3. Сборка исполнителя    WriterBuilder                     ──►  дерево исполнителей (src/Executor/Write, Insert, Update, Delete)
        │
        ▼
4. Выполнение            WriteRootWriter::execute()        ──►  INSERT / UPDATE / DELETE, ключи корней
                                                                нет ресурса или он чужой: 404
```

У записи клиентская ошибка есть и после парсера: существование ресурса известно только базе, поэтому 404 (`WriteNotFoundException`) возникает при выполнении, и уже сделанную часть запроса откатывает транзакция вызывающего. Так же при выполнении возникает 400 (`WriteInvalidAttributeException`), когда значение атрибута не принял метод записи ресурса (`insert()`, `update()`): значения парсер не проверяет. Третья ошибка выполнения — `WriteConstraintException`: запрос метода ресурса нарушил ограничение базы (внешний ключ: 404 — вставка или изменение ссылаются на ресурс, которого нет, 409 — на удаляемый ресурс ещё ссылаются; уникальность — 409; `NOT NULL` и `CHECK` — 400). Все отказы клиенту реализуют `JsonApiExceptionInterface`, см. [Использование](#использование).

### Модель Volcano

Исполнитель устроен по модели итераторов Volcano (Graefe), как исполнители реляционных СУБД: запрос — дерево операторов, каждый оператор — итератор, который по требованию отдаёт следующий элемент своего потока и сам берёт элементы у своих входов.

| Volcano | Здесь |
|---|---|
| `open()` | первый вызов `getIterator()`: создаётся генератор; `EntityScanReader` выполняет запрос только при первом шаге генератора |
| `next()` | очередной шаг генератора (`foreach`, `current()`/`next()`) |
| `close()` | генератор закончился; повторно не открывается |
| оператор с 0 / 1 / 2 входами | листья `EntityScanReader` (SQL) и `ForeignDataScanReader` (чужой источник); унарные `SerializeReader`, `EntitySharedWindowReader`, `SortReader`; бинарные — соединения (`outer`, `inner`), `PreloadReader` (`source`, `preload`), `EntitySharedAdvanceReader` (`data`, `source`) |

Свойства модели, на которые опирается библиотека:

- **Pull, а не push.** Работу запускает потребитель: корень перебирает `json_encode()` документа, корень тянет свои входы, и так до листьев. Данные поднимаются снизу вверх по одному элементу; пока документ не начал перебор, ни один SQL-запрос не выполнен.
- **Конвейер и блокирующие операторы.** Большинство узлов потоковые: элемент проходит наверх, не дожидаясь остальных (`SerializeReader`, `EntitySharedJoinReader`, `MergeNestJoinReader`). Блокирующие узлы читают один вход целиком до первого элемента наверх: `HashNestJoinReader` и `HashOneJoinReader` — `outer` в хеш-таблицу, `HashJoinReader` — `inner`, `SortReader` — весь вход. Память поэтому определяется блокирующими узлами и реестром, а не числом строк в потоке.
- **Фиксированное число входов.** Число входов узла видно по классу, и узел плана и его читатель называются по одной основе (`MergeNestJoinNode` → `MergeNestJoinReader`): план — дерево операторов, дерево читателей — его экземпляр на одно выполнение.

Чем модель отличается от классической:

- **Два вида элементов.** Снизу по потоку идут строки SQL (`array`), выше `SerializeReader` — ресурсы (`ResourceRecord`). Какой поток у узла, написано в его описании («Поток: вход → выход»).
- **Одна строка — несколько ресурсов.** Классический оператор читает свой вход один; здесь строку одного SQL читают несколько `SerializeReader` через `EntitySharedWindowReader`, а `EntitySharedAdvanceReader` сдвигает её один раз за такт. Тройка работает в ногу (lockstep): каждая ветка за такт отдаёт ровно один элемент, отсутствие ресурса — `null` (см. [Одна строка — несколько ресурсов](#одна-строка--несколько-ресурсов)).
- **Соединение не склеивает кортежи.** Выход соединения — элементы `outer`, которым дописана связь; связанные ресурсы в поток не копируются, а попадают в ответ через реестр и обход документа.
- **Побочный эффект — реестр.** `RegisterReader` над каждым сериализатором регистрирует каждый ресурс в общем `ResourceRegistry` (один объект на `type:id`); `PreloadReader` дочитывает свой вход только ради этого эффекта.
- **Одноразовость.** Читатели хранят состояние и выполняются один раз; повторный перебор молча пуст. План переиспользуется, дерево читателей на каждое выполнение строит `ReaderBuilder`.

### Модель оптимизатора

Планировщик (`Plan\Select\SelectPlanner`) — оптимизатор на правилах (rule-based), без модели стоимости и статистики: решения принимаются по форме дерева и описанию ресурсов, поэтому один запрос всегда даёт один и тот же план. План — дерево неизменяемых узлов, и оптимизация — последовательность переписываний дерева в новое дерево.

- **Неизменяемые узлы.** Свойства узлов `readonly`; «изменить» узел — получить копию через `with…()` (clone with). Тот же вход — тот же объект, поэтому нетронутые поддеревья переиспользуются, а результат каждого шага остаётся целым: `plan()` возвращает дерево после каждого шага (`php example/query-plan.php --steps`).
- **Шаг — `PassInterface`:** функция «дерево → дерево», `$step(plan: $plan)`. Проход видит всё дерево и может нести контекст при обходе (`EntityScanNodeDraftPass` знает, внутри строки он или нет; `BuildSqlPass` передаёт ключи соединений сверху вниз).
- **`Rule` — частный случай `PassInterface`:** локальное правило `apply(node)` смотрит только на узел и его прямые входы и возвращает замену или `null`. Обход написан один раз в `Rule`: снизу вверх (входы уже преобразованы, как `transformUp` в Spark Catalyst), полными кругами, пока за круг не случится ни одной замены (фиксированная точка). Замены считаются, деревья не сравниваются.
- **Порядок шагов фиксирован** (`getSteps()`), каждый рассчитан на результат предыдущих. Правило, которое меняет верх строки, должно идти до `close`: после него вход `EntityScanNodeDraft` — только `EntitySharedJoinNode`/`ResourceNode`, иначе `LogicException`.

Шаги идут от логического плана к физическому:

| Шаг | Вид | Что решает |
|---|---|---|
| `nodes` — `fromTree()` | перевод | дерево запроса → узлы; вид соединения — по виду связи, include — левой цепочкой в порядке объявления |
| `separate` — `SeparateForeignDataRule` | логическое переписывание | связь 1-1 с чужим источником выходит из общей строки: `EntitySharedJoinNode` → `HashOneJoinNode` |
| `lift` — `LiftBranchFromOuterRule` | логическое переписывание | ветки владельца строки поднимаются над строкой: все 1-1 собираются в одну строку |
| `order` — `PreloadBelowNestJoinRule` | логическое переписывание | порядок выполнения: справочник (`PreloadNode`) загружается до nest join |
| `close` — `EntityScanNodeDraftPass` | границы запросов | где кончается один SQL-запрос (`EntityScanNodeDraft`), какой ресурс читается из чужого источника (`ForeignDataScanNode`) и какой алгоритм 1:N возможен внутри строки (`HashJoinNode`) |
| `merge` — `HashToMergeRule` | выбор алгоритма | Hash → Merge, где обе стороны можно упорядочить по ключу; порядок у владельца один («интересный порядок», жадно снизу вверх) |
| `sql` — `BuildSqlPass` | генерация | `Select` (pg_builder), параметры и карта колонок у каждого владельца; условия родителей — цепочкой предков (CTE + `IN`); чужому источнику — только ключи соединений |

Чего оптимизатор не делает: не оценивает стоимость, не перебирает альтернативные планы, не переставляет соединения сверх `lift`/`order`. Неверное дерево на входе — ошибка кода (`LogicException`): клиентские ошибки отсеял парсер.

### 1. Парсинг и валидация

Параметры запроса приходят объектом `QueryRequest`: его конструктор разбирает запись параметров в адресе и проверяет её форму. `QueryParser::parse(string $resource, QueryRequest $query_request): array` проверяет его по корневому ресурсу endpoint'а (`CertificateResource::class`) и строит дерево запроса.

```http
GET /certificates?include=provider,detail,delivery,domains.logs&fields[certificate]=code,status HTTP/1.1
Accept: application/vnd.api+json
```

Что клиенту можно, описывает только ресурс: всё, что в нём объявлено, доступно. Подключить можно любую связь из `getRelationships()` (на любую глубину), выбрать — любые публичные атрибуты, фильтровать и сортировать — по атрибутам, где ресурс объявил `filter`/`sort`. Без `fields` клиент получает все атрибуты ресурса, кроме объявленных «только по запросу» (`OPTIONAL`). По связи фильтровать и сортировать нельзя: она описывает только отношение ресурсов. Схемы endpoint'а, которая сужала бы это, пока нет: её добавим, когда всё остальное будет готово.

#### Параметры запроса: `QueryRequest`

Объект хранит только то, что библиотека обрабатывает. Конструктор получает четыре значения в том виде, в котором их разобрал PHP, и сам проверяет и разбирает запись. Запрос `GET /certificates?include=provider,domains.logs&fields[domain]=domain_name&filter[status]=ACTIVE&filter[created_at][gte]=2026-01-01&sort=-created_at&token=abc`:

```php
$query_request = new QueryRequest(
    include: $_GET['include'] ?? null,
    fields: $_GET['fields'] ?? [],
    filter: $_GET['filter'] ?? [],
    sort: $_GET['sort'] ?? null,
);

$query_request->include;   // ['provider', 'domains.logs']
$query_request->fields;    // ['domain' => ['domain_name']]
$query_request->filter;    // ['status' => ['eq' => 'ACTIVE'], 'created_at' => ['gte' => '2026-01-01']]
$query_request->sort;      // ['-created_at']
```

- **Конструктор** — единственное место, которое знает запись параметров в адресе: режет списки через запятую, приводит короткую запись фильтра к `eq`, отвергает значение не той формы (`InvalidQueryException` с именем параметра, 400).
- **Остальных параметров адреса объект не видит**: вызывающий передаёт только эти четыре. Параметр приложения (`token`) поэтому не мешает, но и неизвестный параметр клиента не отвергается — если это нужно, проверяет вызывающий.
- **Значения фильтров — строки**, как в адресе (у оператора `in` — список строк): тип атрибута известен только ресурсу, по нему значение приводит `QueryParser`.
- **Значение по умолчанию** сервер подставляет сам, вместо отсутствующего параметра: `sort: $_GET['sort'] ?? '-created_at'`. Оно действует, только если клиент параметр не прислал, и проходит ту же проверку по ресурсу, что и клиентское.
- **Условий сервера в объекте нет**: ограничение выборки по адресу получает планировщик (см. [Схема адреса: пути и значения](#схема-адреса-пути-и-значения)).
- **Списки массивом** (`include[]=provider`) не принимаются: JSON:API задаёт список через запятую. Массивом можно прислать только значение оператора `in`.

#### Дерево запроса

Корень дерева — ресурс endpoint'а, дочерние узлы — подключённые через `include` ресурсы. `php example/query-tree.php` без аргумента печатает дерево для `GET /certificates?include=provider,detail,delivery,domains.logs` (без `fields`, поэтому у каждого ресурса набор атрибутов по умолчанию); `php example/query-tree.php '<URL>'` — дерево любого запроса. То же дерево записано константой `TREE` в `example/query-plan.php`, вход планировщика без парсера:

```php
[
    'resource' => CertificateResource::class,
    'fields' => ['code', 'nominal', 'currency', 'status', 'created_at', 'provider'],
    'filters' => [],
    'sort' => [],
    'includes' => [
        'provider' => [
            'type' => QueryParser::MANY_TO_ONE,
            'relation' => ['provider_id', 'id'],
            'resource' => [
                'resource' => ProviderResource::class,
                'fields' => ['name', 'website', 'created_at'],
                'filters' => [],
                'sort' => [],
                'includes' => [],
            ],
        ],
        'detail' => [
            'type' => QueryParser::ONE_TO_ONE,
            'relation' => ['id', 'certificate_id'],
            'resource' => [
                'resource' => DetailResource::class,
                'fields' => ['buyer_email', 'recipient_name', 'recipient_email', 'greeting_text', 'design_template_id'],
                'filters' => [],
                'sort' => [],
                'includes' => [],
            ],
        ],
        'delivery' => [
            'type' => QueryParser::ONE_TO_ONE,
            'relation' => ['id', 'certificate_id'],
            'resource' => [
                'resource' => DeliveryResource::class,
                'fields' => ['delivery_channel', 'is_sent', 'external_provider_id'],
                'filters' => [],
                'sort' => [],
                'includes' => [],
            ],
        ],
        'domains' => [
            'type' => QueryParser::ONE_TO_MANY,
            'relation' => ['id', 'certificate_id'],
            'resource' => [
                'resource' => DomainResource::class,
                'fields' => ['domain_name', 'is_primary', 'created_at'],
                'filters' => [],
                'sort' => [],
                'includes' => [
                    'logs' => [
                        'type' => QueryParser::ONE_TO_MANY,
                        'relation' => ['id', 'domain_id'],
                        'resource' => [
                            'resource' => LogResource::class,
                            'fields' => ['log_level', 'message', 'created_at'],
                            'filters' => [],
                            'sort' => [],
                            'includes' => [],
                        ],
                    ],
                ],
            ],
        ],
    ],
]
```

С `fields[certificate]=code,status` из запроса выше у корня было бы `'fields' => ['code', 'status']`; остальное дерево то же.

| Поле узла | Описание |
|---|---|
| `resource` | Класс ресурса: у корня — ресурс endpoint'а, у остальных — из связи родителя. |
| `fields` | Выбранные атрибуты и связи по внешнему ключу (имена в API). Без `fields[<type>]` — набор по умолчанию (`getDefaultAttributes()`): публичные атрибуты ресурса, кроме объявленных `OPTIONAL`, и связи по внешнему ключу (`provider`). Назвать в `fields` можно любой публичный атрибут (`getPublicAttributes()`), в том числе `OPTIONAL`. |
| `filters` | Список записей, объединяются через AND; вид записи — в ключе `type`. `{type: 'comparison', attribute, operator, value}` (`QueryParser::FILTER_COMPARISON`) — сравнение атрибута: значение уже приведено по `type` атрибута; у `in` — список, у `null` — bool. `{type: 'exists', relationship, value: true}` (`QueryParser::FILTER_EXISTS`) — наличие связи 1-1; лежит в узле ресурса-владельца связи, `value` всегда `true` (ключ оставлен на будущее отрицание). Запись без `type` в написанном руками дереве — `LogicException` планировщика. |
| `sort` | `[{attribute, descending, position}]` — поля сортировки этого ресурса; `position` — место поля в параметре `sort`, общий порядок полей разных ресурсов. |
| `includes` | Ключ — имя связи; значение — вид связи (`ONE_TO_ONE`/`MANY_TO_ONE`/`ONE_TO_MANY`, по классу связи `OneToOne`/`ManyToOne`/`OneToMany`), её колонки `relation` (`[колонка родителя, колонка ресурса]`) и узел ресурса. |

В дереве только атрибуты, без колонок: атрибут в колонки модели переводит планировщик. Путь узла и его тип в дереве не хранятся: тип есть у ресурса, путь вычисляется при обходе. Структура дерева заморожена: планировщик берёт из него данные как есть.

Правила:

- **Параметры запроса:** только `include`, `fields`, `filter`, `sort`. Любой другой (`page`, …) — 400: JSON:API требует отвечать ошибкой на неподдерживаемые параметры.
- **`include`:** путь `domains.logs` подключает и `domains`, и `logs`. Имя — любая связь из `getRelationships()` ресурса родителя. Нет такой связи — 400.
- **`fields[<type>]`:** `<type>` — JSON:API `type` ресурса (`fields[certificate]`, `fields[domain]`). Имя не из публичных атрибутов ресурса или ресурс, не подключённый через `include`, — 400.
- **Циклы:** класс ресурса не может повториться на пути от корня до узла (`include=domains.certificate.domains`) — 400 с путём, где найден цикл. В разных ветках один класс допустим.
- **Маршрут** (`/certificates/1`) парсер не разбирает: схему адреса (`Schema`) со значениями получает планировщик — `SelectPlanner::plan(tree, schema)`, см. [Схема адреса: пути и значения](#схема-адреса-пути-и-значения).

#### `filter`

Фильтр объявляет ресурс: `filter` в описании атрибута — разрешённые операторы, case'ы enum `Operator`. Клиенту доступны ровно эти фильтры и операторы. В примере объявлены `certificate.status` (`eq`, `ne`), `certificate.created_at` (`gte`, `lt`) и `delivery.is_sent` (`eq`):

```php
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq, Operator::Ne])]
final class CertificateResource extends AbstractResource implements SerializeInterface
```

| Оператор | `Operator` | SQL |
|----------|------------|-----|
| `eq` | `Eq` | `=` |
| `ne` | `Ne` | `IS DISTINCT FROM`: строка с `NULL` в колонке тоже «не равна» значению и остаётся в ответе (с `<>` она бы пропала) |
| `lt` | `Lt` | `<` |
| `gt` | `Gt` | `>` |
| `lte` | `Lte` | `<=` |
| `gte` | `Gte` | `>=` |
| `null` | `IsNull` | пуста ли колонка: `filter[deleted_at][null]=true` — `IS NULL`, `=false` — `IS NOT NULL`. Значение — `true`/`false` (`1`/`0`) при любом типе атрибута; условие без параметра |
| `in` | `In` | значение из списка: `filter[id][in]=12,15,48` → `t0.id IN (:t0_id_0, :t0_id_1, :t0_id_2)`, по параметру на значение; каждое значение приводится по типу атрибута; строка с `NULL` в колонке под условие не попадает |

Синтаксис — `filter[<путь>.<атрибут>][<оператор>]=<значение>`:

```
filter[status]=ACTIVE                         → eq по умолчанию
filter[status][in]=ACTIVE,USED                → in
filter[created_at][gte]=2026-01-01
filter[delivery.is_sent]=true                 → фильтр подключённого ресурса
filter[delivery][exists]=true                 → только сертификаты, у которых есть delivery
```

**Фильтр по наличию связи** — `filter[<путь>.<связь>][exists]=true`. В список попадают только ресурсы, у которых связь «один к одному» не пуста:

```
GET /employees?include=driver&filter[driver][exists]=true                              сотрудники-водители
GET /employees?include=driver,account&filter[driver][exists]=true&filter[account][exists]=true    водители с аккаунтом
GET /employees?include=driver&filter[driver][exists]=true&filter[driver.category]=C    водители категории C
GET /assets?include=vehicle.registration&filter[vehicle.registration][exists]=true     объекты, у чьей машины есть регистрация
```

- Объявлять в ресурсе ничего не нужно: наличие связи клиент и так видит через `include`. Это не фильтр связи по значению — `filter[provider]=2` по-прежнему 400.
- В SQL связь становится `JOIN` вместо `LEFT JOIN` (узел плана `EntitySharedInnerJoinNode`). Соединение — часть `FROM` строки, поэтому повторяется в CTE подключённых ресурсов: дети читаются только для отобранных родителей.
- Фильтр по атрибуту связи сам родителей не отбирает (строка без связи остаётся, см. [WHERE](#where)); вместе с `exists` он даёт «связь есть и подходит».
- Вложенный путь делает обязательным весь путь: при `filter[vehicle.registration][exists]=true` объекты без машины в список не попадают.
- Ограничения, всё остальное — 400: связь и весь путь до неё — «один к одному» сущностей в одной строке запроса (не «один ко многим», не связь по внешнему ключу, не чужой источник); связь названа в `include`; значение — только `true`, отрицания («связи нет») нет. Фильтр без `include` и фильтр по связи «один ко многим» не сделаны: им нужен подзапрос в `WHERE`, а не соединение.

- Фильтр должен быть разрешён ресурсом (`Unknown filter`), оператор — из `filter` атрибута, значение — соответствовать `type` (`INT` — целое, `BOOL` — `true`/`false`/`1`/`0`, `DATE` — `YYYY-MM-DD`, `DATETIME` — ISO 8601). Иначе 400.
- Строка — валидный UTF-8 без нулевых байтов: драйвер обрезал бы значение на `\0`.
- Пустой список `in` — 400. Несколько условий одного или разных атрибутов объединяются через AND.

#### `sort`

Параметр JSON:API `sort`: поля через запятую, `-` — по убыванию, поле подключённого ресурса — с путём:

```
sort=-created_at,provider.name,domains.domain_name
```

Сортировать можно по атрибутам с `sort: true` в ресурсе. Поле попадает в `sort` своего ресурса в дереве; `position` хранит общий порядок. Поле без разрешения, ресурс не из `include`, пустое поле или повтор — 400. `NULL` сортируется по правилам PostgreSQL: последним по возрастанию, первым по убыванию. В SQL сортировка идёт только у владельца строки (см. [ORDER BY](#order-by)).

### 2. Планирование

План (`src/Plan`, по операторам: `Plan/Select/`, `Plan/Insert/`, `Plan/Update/`, `Plan/Delete/`, общее для записи — `Plan/Write/`; выборка перенесена из прототипа `../php-tests/src/test24.php`) отделён от выполнения (`src/Executor`; как и планировщики, по операторам: читатели выборки — `Executor/Select/`, исполнители записи — `Executor/Write/`, `Insert/`, `Update/`, `Delete/`): план — неизменяемые узлы без состояния, которые строит и переписывает планировщик; читатели — состояние одного выполнения. План можно выполнять сколько угодно раз, дерево читателей — один. `Executor` зависит от `Plan`, но не наоборот.

Как устроены шаги и почему план без модели стоимости — [Модель оптимизатора](#модель-оптимизатора).

#### Узлы плана

Число входов узла задаёт его класс (модель Volcano). Узел плана и читатель, который его выполняет, называются по одной основе (`HashNestJoinNode` → `HashNestJoinReader`).

| Узел | Входы | Что значит | Откуда берётся |
|---|---|---|---|
| `ResourceNode(resource, fields, filters, sort)` | 0 | Таблица ресурса: модель данных ресурса в FROM запроса, которым владеет ближайший `EntityScanNodeDraft` над ним. Своего запроса нет. | ресурс дерева запроса |
| `EntityScanNodeDraft(input, order)` | 1 | Владелец одного SQL-запроса, даже из одного ресурса. Вход — верх строки: `EntitySharedJoinNode` (ресурс со своими 1-1) или `ResourceNode`. Самый левый `ResourceNode` — владелец строки (`getRootResourceNode()`). Хранит порядок потока и собирает свой запрос (`withSelect()`). | шаг `close` |
| `EntityScanNode(input, order, select, columns, parameters)` | 1 | Тот же владелец после шага `sql`: вход и порядок как у `EntityScanNodeDraft`, плюс собранный `Select`, его параметры и карта колонок строки — все обязательные. План без шага `sql` виден по классу: в нём остались `EntityScanNodeDraft`, и `ReaderBuilder` его не выполняет. | шаг `sql` |
| `ForeignDataScanNode(input, order, keys)` | 1 | Ресурс над чужим источником (`Model\ForeignDataSource`): отдельный лист без SQL, читает код источника. Вход — один `ResourceNode`. Узел отдаёт сборщику класс источника, колонки, условия и сортировку клиента в колонках. | шаг `close` |
| `EntitySharedJoinNode` | 2 | 1-1 в той же строке: inner присоединяется `LEFT JOIN`. | `ONE_TO_ONE` |
| `EntitySharedInnerJoinNode` | 2 | То же соединение, но обязательное: `JOIN`, строка без inner в результат не попадает. Наследник `EntitySharedJoinNode`. | `ONE_TO_ONE`, названная фильтром `exists` (и связи 1-1 на пути к ней) |
| `HashOneJoinNode` | 2 | 1-1 между потоками: одна из сторон — чужой источник, в общую строку она не входит. | шаг `separate` |
| `PreloadNode` | 2 | Многие к одному: inner — отдельный запрос, загружается в реестр после outer. | `MANY_TO_ONE` |
| `HashNestJoinNode` | 2 | 1:N над строкой: хеш по outer, inner — отдельный запрос. | `ONE_TO_MANY` |
| `MergeNestJoinNode` | 2 | 1:N слиянием: обе стороны упорядочены по ключу связи. | шаг `merge` |
| `HashJoinNode` | 2 | 1:N у 1-1 ресурса внутри строки: outer — поток строки, его нельзя читать наперёд, поэтому хеш по inner. | шаг `close` |

Соединение — `JoinNode(name, relation, outer, inner)`: `name` — имя связи в документе, `relation` — `[колонка outer, колонка inner]` (колонки моделей ресурсов). Изменить узел нельзя, только получить копию через `with…()` (clone with, PHP 8.5); тот же вход — тот же объект, поэтому нетронутые поддеревья переиспользуются.

#### Шаги

`SelectPlanner::plan($tree)` возвращает дерево после каждого шага (`nodes`, `separate`, `lift`, `order`, `close`, `merge`, `sql`); `SelectPlanPrinter::getTree()` печатает любое из них. Шаг — `PassInterface` (дерево → дерево); `Rule` — локальное правило, которое применяется снизу вверх до фиксированной точки.

**`nodes` — `fromTree()`.** Ресурс дерева запроса становится `ResourceNode`, каждый include — соединением по виду связи. Include навешиваются левой цепочкой в порядке объявления: каждый следующий — новый корень, всё построенное до него — его outer.

```
HashNestJoinNode domains
  outer: EntitySharedJoinNode delivery
    outer: EntitySharedJoinNode detail
      outer: PreloadNode provider
        outer: ResourceNode CertificateResource
        inner: ResourceNode ProviderResource
      inner: ResourceNode DetailResource
    inner: ResourceNode DeliveryResource
  inner: HashNestJoinNode logs
    outer: ResourceNode DomainResource
    inner: ResourceNode LogResource
```

**`separate` — `SeparateForeignDataRule`.** Связь 1-1, у которой хотя бы одна сторона читается из чужого источника (`Model\ForeignDataSource`), выходит из общей строки: `EntitySharedJoin(A, B) → HashOneJoin(A, B)`. Общая строка — один SQL-запрос, а у чужого источника SQL нет. Дальше `HashOneJoinNode` — обычная ветка. В плане примера чужих источников нет, шаг ничего не меняет.

**`lift` — `LiftBranchFromOuterRule`.** Ветка в outer общей строки поднимается над ней: `EntitySharedJoin(Branch(A, C), B) → Branch(EntitySharedJoin(A, B), C)`. Так все 1-1 оказываются под ветками, даже если ветка объявлена раньше (`provider` до `detail`). Ключ ветки по-прежнему берётся у записей A. Ветки 1-1 ресурса (из inner) не поднимаются: их outer — другой ресурс, они остаются внутри строки.

**`order` — `PreloadBelowNestJoinRule`.** `PreloadNode` опускается под nest join, ближе к строке: `Preload(NestJoin(A, B), C) → NestJoin(Preload(A, C), B)`. Меняется только порядок выполнения: справочник загружается до nest join.

**`close` — `EntityScanNodeDraftPass`.** Над каждым запросом ставится его владелец `EntityScanNodeDraft`: над верхом каждой строки и над каждым `ResourceNode` вне строки. `HashNestJoinNode` внутри строки становится `HashJoinNode`. Над ресурсом чужого источника вместо владельца сразу ставится `ForeignDataScanNode` — отдельный лист без SQL; связь 1-1 с чужим источником, оставшаяся внутри строки (у 1-1 ресурса), — `LogicException`: не поддержано.

**`merge` — `HashToMergeRule`.** `HashNestJoinNode` → `MergeNestJoinNode`, если обе стороны можно упорядочить по ключу связи: outer — по колонке родителя, inner — по колонке ребёнка. Порядок задаёт только владелец запроса (`order`); у него одна ориентация, и занятый другим Merge или клиентским `sort` владелец отказывает. Правило идёт снизу вверх, поэтому глубокие соединения занимают порядок первыми: `logs` получает Merge (домены по `id`), а `domains` над ним остаётся Hash. Чужой источник по ключу не отсортировать: он принимает порядок, только если ключ связи — первая колонка его ориентации чтения (`SelectForeignDataInterface::getReadOrientation()`). TODO: колонки порядка не квалифицированы ресурсом.

План после `merge` для `include=provider,detail,delivery,domains.logs`:

```
HashNestJoinNode domains
  outer: PreloadNode provider
    outer: EntityScanNodeDraft row CertificateResource
      input: EntitySharedJoinNode delivery
        outer: EntitySharedJoinNode detail
          outer: ResourceNode CertificateResource
          inner: ResourceNode DetailResource
        inner: ResourceNode DeliveryResource
    inner: EntityScanNodeDraft row ProviderResource
      input: ResourceNode ProviderResource
  inner: MergeNestJoinNode logs
    outer: EntityScanNodeDraft row DomainResource (order by id)
      input: ResourceNode DomainResource
    inner: EntityScanNodeDraft row LogResource (order by domain_id)
      input: ResourceNode LogResource
```

Четыре владельца — четыре SQL-запроса: сертификаты с деталями и доставкой одной строкой, провайдеры, домены, логи.

### 3. SQL

Последний шаг `sql` — `BuildSqlPass`: SQL появляется в плане только здесь, когда дерево уже окончательное. Проход идёт сверху вниз и передаёт ключи соединений к владельцам, которые сами их не видят: соединение отдаёт в outer пришедшие сверху ключи и свой `relation[0]`, в inner — только `relation[1]`. По outer ключи доходят до владельца строки, к которой присоединяется ветка (`provider_id` и `id` — до строки сертификатов). Каждый владелец собирает свой запрос сам и заменяется на `EntityScanNode`: `EntityScanNodeDraft::withSelect($keys)` обходит свою строку слева направо, ресурсы получают алиасы `t0`, `t1`… (таблицы внутри модели ресурса — `t0_1`, `t0_2`…, их задаёт `ModelTree`). SQL строится узлами [pg_builder](https://github.com/sad-spirit/pg-builder), без склейки строк.

#### Список колонок и FROM

- У каждого ресурса строки: первичный ключ (он даёт `id`, а `NULL` в нём — ресурса в строке нет), колонки атрибутов `fields` (у составного — все, у связи по внешнему ключу — колонка ключа) и ключи соединений.
- Колонка выводится как `<алиас ресурса>_<колонка модели>` (`t1_buyer_email`): имена не совпадают, даже если у двух таблиц есть `certificate_id`.
- FROM — `ModelTree::getFrom()` каждого ресурса, только с нужными таблицами (`LEFT JOIN` модели без нужных колонок отбрасывается). У сущности с условием (`getCondition()`) на месте таблицы стоит подзапрос `(select * from <таблица> where <условие>) as t1` — см. [Сущность](#сущность). Нужны колонки списка, колонки фильтров и (у владельца) колонки `ORDER BY`; последние две в список не выводятся.
- 1-1 ресурсы присоединяются `LEFT JOIN` (обязательная связь, `EntitySharedInnerJoinNode`, — `JOIN`), в `ON` — только условие связи `relation`.

#### WHERE

Фильтры ресурсов строки, все через `AND`; в `ON` они не идут:

- фильтр владельца строки (`t0`) — условие как есть: `t0.status = :t0_status_0`;
- фильтры 1-1 ресурса — одной группой `(t1.pk IS NULL OR (…))`: строка без этого ресурса остаётся, а строка, где ресурс есть, но не прошёл фильтр, выпадает;
- значение — именованный параметр `:<алиас>_<колонка>_<номер>`; значения лежат в `EntityScanNode::parameters` уже скалярами (`date` — `Y-m-d`, `datetime` — `Y-m-d H:i:s.uP`) и привязываются при выполнении.

#### ORDER BY

Порядок строк — порядок ресурса-владельца (`t0`); сортировки 1-1 ресурсов на него не влияют:

1. `order` — ключ, который занял `HashToMergeRule` (порядок на входах `MergeNestJoinReader` проверяет `AscendingKeyReader`);
2. клиентский `sort` владельца по `position`, `DESC` у `descending`;
3. первичный ключ владельца, если его ещё нет: порядок однозначен от запуска к запуску.

#### Результат

У каждого владельца после шага: `select` (pg_builder `Select`), `parameters` и `columns` — по ресурсу строки слева направо: класс, алиас, карта «колонка модели → колонка строки», `fields` и ключи соединений. По `columns` читатели собирают ресурсы из строки (см. [Сериализация](#сериализация)). `SelectPlanPrinter::getQueries()` печатает SQL и параметры:

```sql
-- сертификаты с деталями и доставкой (одна строка — три ресурса)
select t0.id as t0_id, t0.code as t0_code, t0.nominal as t0_nominal, t0.currency as t0_currency,
       t0.status as t0_status, t0.created_at as t0_created_at, t0.provider_id as t0_provider_id,
       t1.certificate_id as t1_certificate_id, t1.buyer_email as t1_buyer_email, …,
       t2.certificate_id as t2_certificate_id, t2.delivery_channel as t2_delivery_channel, …
from certificates as t0
left join certificate_details as t1 on t0.id = t1.certificate_id
left join certificate_delivery_meta as t2 on t0.id = t2.certificate_id
order by t0.id

-- провайдеры
select t0.id as t0_id, t0."name" as t0_name, t0.website as t0_website, t0.created_at as t0_created_at
from providers as t0 order by t0.id

-- домены: по id — для слияния с логами; certificate_id — ключ связи domains;
-- p1 — строка сертификатов как есть (цепочка предков), без фильтров у неё WHERE пуст
with p1 as (
    select t0.id as id from certificates as t0
    left join certificate_details as t1 on t0.id = t1.certificate_id
    left join certificate_delivery_meta as t2 on t0.id = t2.certificate_id
)
select t0.id as t0_id, t0.domain_name as t0_domain_name, t0.is_primary as t0_is_primary,
       t0.created_at as t0_created_at, t0.certificate_id as t0_certificate_id
from domains as t0 where t0.certificate_id in ( select id from p1 ) order by t0.id

-- логи: по domain_id (order), затем по id; предки — домены (p1) и сертификаты (p2)
with p2 as ( …та же строка сертификатов… ),
p1 as ( select t0.id as id from domains as t0 where t0.certificate_id in ( select id from p2 ) )
select t0.id as t0_id, t0.log_level as t0_log_level, t0.message as t0_message,
       t0.created_at as t0_created_at, t0.domain_id as t0_domain_id
from domain_logs as t0 where t0.domain_id in ( select id from p1 ) order by t0.domain_id, t0.id
```

С фильтрами (`include=delivery&fields[certificate]=code,status&fields[delivery]=is_sent&filter[status]=ACTIVE&filter[delivery.is_sent]=true`):

```sql
select t0.id as t0_id, t0.code as t0_code, t0.status as t0_status,
       t1.certificate_id as t1_certificate_id, t1.is_sent as t1_is_sent
from certificates as t0
left join certificate_delivery_meta as t1 on t0.id = t1.certificate_id
where t0.status = :t0_status_0 and ( t1.certificate_id is null or t1.is_sent = :t1_is_sent_1 )
order by t0.id
-- parameters: {"t0_status_0": "ACTIVE", "t1_is_sent_1": true}
```

#### Цепочка предков

Дочерний запрос не получает ключи родителей списком `IN (1, 2, …)`: он повторяет условия всех предков, и база возвращает только детей тех родителей, что попадут в ответ. Условия должны повторяться точно: слабее — лишние строки, сильнее — потерянные дети.

Каждый шаг через соединение не 1-1 (`HashNestJoinNode`, `MergeNestJoinNode`, `HashJoinNode`) — CTE и `IN (подзапрос)`:

- запрос outer становится CTE `p{n}` запроса inner. Outer — поддерево: его запрос — `EntityScanNodeDraft`, до которого спускаемся по outer;
- тело CTE — FROM строки outer как есть (все её 1-1 ресурсы через `LEFT JOIN`, ничего не отбрасывается), её WHERE целиком (фильтры владельца и группы `(pk IS NULL OR …)` 1-1 ресурсов) и её собственные предки; в списке колонок только ключ `relation[0]` под своим именем (из ресурса, которому он принадлежит, — владельца строки или 1-1 ресурса), без `ORDER BY`;
- inner получает `WHERE relation[1] IN (select ключ from p{n})` — полусоединение: без ограничения на число родителей, строки не размножаются, уникальность ключа не важна;
- список `WITH` плоский, от дальнего предка к ближнему (`pn`, …, `p1`: CTE ссылается только на объявленные раньше), имена `p1`, `p2`… по глубине от inner; внутри каждого CTE алиасы снова с `t0` (своя область видимости);
- параметры фильтров предка получают префикс CTE (`:p1_t0_status_0`) и лежат в `parameters` дочернего запроса вместе с его собственными;
- CTE ставится всегда, даже если у предка нет фильтров и его WHERE пуст. Таблица сущности может быть view со своими условиями (например, по активному пользователю) или таблицей под RLS: какие строки родителя видны, знает только запрос родителя. Без CTE дочерний запрос прочитал бы детей невидимых родителей — лишние строки и обход ограничений доступа.

Цепочку собирает `BuildSqlPass`: она идёт сверху вниз, как ключи, — outer получает цепочку соединения как есть, inner — с новым ближайшим предком спереди. Сам запрос строит `EntityScanNodeDraft::withSelect($keys, $ancestors)`. Для `include=delivery,domains.logs&filter[status]=ACTIVE&filter[delivery.is_sent]=true` (`php example/certificates.php '<URL>'`) запрос логов:

```sql
with p2 as (
    select t0.id as id
    from certificates as t0
    left join certificate_delivery_meta as t1 on t0.id = t1.certificate_id
    where t0.status = :p2_t0_status_0 and ( t1.certificate_id is null or t1.is_sent = :p2_t1_is_sent_1 )
), p1 as (
    select t0.id as id from domains as t0 where t0.certificate_id in ( select id from p2 )
)
select t0.id as t0_id, t0.log_level as t0_log_level, t0.message as t0_message, t0.created_at as t0_created_at, t0.domain_id as t0_domain_id
from domain_logs as t0
where t0.domain_id in ( select id from p1 )
order by t0.domain_id, t0.id
-- parameters: {"p2_t0_status_0": "ACTIVE", "p2_t1_is_sent_1": true}
```

У 1:N внутри строки (`HashJoinNode` у 1-1 ресурса) предок — запрос самой строки, а ключ берётся у 1-1 ресурса: `select t1.certificate_id as certificate_id from certificates as t0 left join certificate_delivery_meta as t1 …`.

`PreloadNode` (`ManyToOne`) CTE не получает: ресурс по такой связи считается небольшим словарём и читается целиком; в `included` всё равно попадают только те, на кого ссылаются. `LEFT JOIN` 1-1 ресурсов из тела CTE пока не отбрасываются, даже без фильтров по ним (оптимизация на потом).

На чужом источнике цепочка обрывается: условий родителя он не получает (SQL у него нет), и запрос ребёнка под ним не получает CTE — повторять нечего. Поэтому ребёнок без родителя — не ошибка: `HashNestJoinReader` и `MergeNestJoinReader` его пропускают (см. [Связи между запросами](#связи-между-запросами)).

### 4. Сборка исполнителя

`ReaderBuilder(PDO, ContainerInterface)` собирает по плану после шага `sql` дерево читателей (контейнер PSR-11 — источник объектов клиентских классов, см. [Зависимости](#зависимости)): `build($plan, $registry, $arguments)` — само дерево, `execute($plan, $arguments)` — `Document` над ним с новым `ResourceRegistry`. `$arguments` (по умолчанию пусто) — аргументы маршрута: значения одного выполнения, которых нет в плане; их получает каждый чужой источник. Сборщик состояния выполнения не хранит; на каждое выполнение — новый вызов.

| Узел плана | Читатели |
|---|---|
| `EntityScanNode` с одним ресурсом | `RegisterReader(SerializeReader(EntityScanReader(pdo, sql, parameters), resource, columns[0]), registry)` |
| `EntityScanNode` со строкой | `EntityScanReader` → `EntitySharedWindowReader`; поток строки по её узлам; сверху `EntitySharedAdvanceReader(data, поток строки)` |
| `ResourceNode` внутри строки | `RegisterReader(SerializeReader(EntitySharedWindowReader, resource, следующая запись columns), registry)` — записи идут в порядке обхода строки (outer раньше inner), как их записал `withSelect()` |
| `EntitySharedJoinNode` | `EntitySharedJoinReader(outer, inner, name)` |
| `HashJoinNode` (внутри строки) | `HashJoinReader(поток строки, запрос inner, relation[0], relation[1], name)` |
| `ForeignDataScanNode` | `RegisterReader(SerializeReader(ForeignDataScanReader(объект источника из контейнера, колонки, условия, сортировка, аргументы маршрута), resource, запись колонок узла), registry)` |
| `HashOneJoinNode` | `HashOneJoinReader(outer, inner, relation[0], relation[1], name)` |
| `PreloadNode` | `PreloadReader(source: outer, preload: inner)` |
| `HashNestJoinNode` | `HashNestJoinReader(outer, inner, relation[0], relation[1], name)` |
| `MergeNestJoinNode` | `MergeNestJoinReader(UniqueAscendingKeyReader(outer, relation[0]), AscendingKeyReader(inner, relation[1]), relation[0], relation[1], name)` |

Ошибки плана — `LogicException` при сборке, до выполнения: план без шага `sql` (в нём остался `EntityScanNodeDraft`), `ResourceNode`/`EntitySharedJoinNode`/`HashJoinNode` вне строки, `HashNestJoinNode`/`MergeNestJoinNode`/владелец запроса внутри строки, записи `columns` не того ресурса.

Дерево читателей для плана выше (топология та же, что у дерева, собранного руками в `example/document.php`):

```
HashNestJoinReader domains (id ← certificate_id)
├─ outer: PreloadReader
│   ├─ source: EntitySharedAdvanceReader
│   │   └─ EntitySharedJoinReader delivery
│   │       ├─ EntitySharedJoinReader detail
│   │       │   ├─ Register ─► SerializeReader certificate (t0) ─┐
│   │       │   └─ Register ─► SerializeReader detail (t1) ──────┼─► EntitySharedWindowReader ─► EntityScanReader сертификатов
│   │       └─ Register ─► SerializeReader delivery (t2) ────────┘
│   └─ preload: Register ─► SerializeReader provider ─► EntityScanReader провайдеров
└─ inner: MergeNestJoinReader logs (id ← domain_id)
    ├─ UniqueAscending id ─► Register ─► SerializeReader domain ─► EntityScanReader доменов
    └─ Ascending domain_id ───► Register ─► SerializeReader log ────► EntityScanReader логов
```

`Register` — `RegisterReader(source, registry)`: стоит над каждым сериализатором и кладёт его ресурсы в общий `ResourceRegistry`. `Ascending` — `AscendingKeyReader(source, key)`: проверяет порядок ключей на входах слияния (на входе outer — его строгий наследник `UniqueAscendingKeyReader`).

#### Пример: `example/query-plan.php`

`example/query-plan.php` проходит стадии 2–6 без парсера: дерево запроса `TREE` (см. [Дерево запроса](#дерево-запроса)) → план → дерево читателей → документ.

```php
$steps = (new SelectPlanner())->plan(tree: TREE);       // дерево после каждого шага
$plan = $steps['sql'];                                 // план с SQL

$builder = new ReaderBuilder(pdo: getPDO(), container: new ArrayContainer(services: ExampleResources::getAll(pdo: getPDO())));   // контейнер с объектами ресурсов
$flow = $builder->build(plan: $plan, registry: new ResourceRegistry());   // дерево читателей на одно выполнение
echo json_encode($flow->explain(), JSON_PRETTY_PRINT);                   // топология, ничего не выполняя

echo json_encode($builder->execute(plan: $plan));     // новое дерево читателей, выполняется внутри json_encode()
```

`php example/query-plan.php --explain` печатает дерево читателей для этого плана (ниже классы без пространства имён; SQL сертификатов печатается у каждого потребителя `EntitySharedWindowReader` и здесь сокращён после первого раза):

```json
{
    "node": "HashNestJoinReader",
    "name": "domains",
    "outer_key": "id",
    "inner_key": "certificate_id",
    "outer": {
        "node": "PreloadReader",
        "source": {
            "node": "EntitySharedAdvanceReader",
            "data": {
                "node": "EntitySharedWindowReader",
                "source": {
                    "node": "EntityScanReader",
                    "sql": "select t0.id as t0_id, t0.code as t0_code, t0.nominal as t0_nominal, t0.currency as t0_currency, t0.status as t0_status, t0.created_at as t0_created_at, t0.provider_id as t0_provider_id, t1.certificate_id as t1_certificate_id, t1.buyer_email as t1_buyer_email, t1.recipient_name as t1_recipient_name, t1.recipient_email as t1_recipient_email, t1.greeting_text as t1_greeting_text, t1.design_template_id as t1_design_template_id, t2.certificate_id as t2_certificate_id, t2.delivery_channel as t2_delivery_channel, t2.is_sent as t2_is_sent, t2.external_provider_id as t2_external_provider_id from certificates as t0 left join certificate_details as t1 on t0.id = t1.certificate_id left join certificate_delivery_meta as t2 on t0.id = t2.certificate_id order by t0.id"
                }
            },
            "source": {
                "node": "EntitySharedJoinReader",
                "name": "delivery",
                "outer": {
                    "node": "EntitySharedJoinReader",
                    "name": "detail",
                    "outer": {
                        "node": "RegisterReader",
                        "source": {
                            "node": "SerializeReader",
                            "resource": "CertificateResource",
                            "alias": "t0",
                            "fields": ["code", "nominal", "currency", "status", "created_at", "provider"],
                            "source": {
                                "node": "EntitySharedWindowReader",
                                "source": {
                                    "node": "EntityScanReader",
                                    "sql": "… (тот же SQL сертификатов)"
                                }
                            }
                        }
                    },
                    "inner": {
                        "node": "RegisterReader",
                        "source": {
                            "node": "SerializeReader",
                            "resource": "DetailResource",
                            "alias": "t1",
                            "fields": ["buyer_email", "recipient_name", "recipient_email", "greeting_text", "design_template_id"],
                            "source": {
                                "node": "EntitySharedWindowReader",
                                "source": {
                                    "node": "EntityScanReader",
                                    "sql": "… (тот же SQL сертификатов)"
                                }
                            }
                        }
                    }
                },
                "inner": {
                    "node": "RegisterReader",
                    "source": {
                        "node": "SerializeReader",
                        "resource": "DeliveryResource",
                        "alias": "t2",
                        "fields": ["delivery_channel", "is_sent", "external_provider_id"],
                        "source": {
                            "node": "EntitySharedWindowReader",
                            "source": {
                                "node": "EntityScanReader",
                                "sql": "… (тот же SQL сертификатов)"
                            }
                        }
                    }
                }
            }
        },
        "preload": {
            "node": "RegisterReader",
            "source": {
                "node": "SerializeReader",
                "resource": "ProviderResource",
                "alias": "t0",
                "fields": ["name", "website", "created_at"],
                "source": {
                    "node": "EntityScanReader",
                    "sql": "select t0.id as t0_id, t0.\"name\" as t0_name, t0.website as t0_website, t0.created_at as t0_created_at from providers as t0 order by t0.id"
                }
            }
        }
    },
    "inner": {
        "node": "MergeNestJoinReader",
        "name": "logs",
        "outer_key": "id",
        "inner_key": "domain_id",
        "outer": {
            "node": "UniqueAscendingKeyReader",
            "key": "id",
            "source": {
                "node": "RegisterReader",
                "source": {
                    "node": "SerializeReader",
                    "resource": "DomainResource",
                    "alias": "t0",
                    "fields": ["domain_name", "is_primary", "created_at"],
                    "source": {
                        "node": "EntityScanReader",
                        "sql": "with p1 as ( select t0.id as id from certificates as t0 left join certificate_details as t1 on t0.id = t1.certificate_id left join certificate_delivery_meta as t2 on t0.id = t2.certificate_id ) select t0.id as t0_id, t0.domain_name as t0_domain_name, t0.is_primary as t0_is_primary, t0.created_at as t0_created_at, t0.certificate_id as t0_certificate_id from domains as t0 where t0.certificate_id in ( select id from p1 ) order by t0.id"
                    }
                }
            }
        },
        "inner": {
            "node": "AscendingKeyReader",
            "key": "domain_id",
            "source": {
                "node": "RegisterReader",
                "source": {
                    "node": "SerializeReader",
                    "resource": "LogResource",
                    "alias": "t0",
                    "fields": ["log_level", "message", "created_at"],
                    "source": {
                        "node": "EntityScanReader",
                        "sql": "with p2 as ( select t0.id as id from certificates as t0 left join certificate_details as t1 on t0.id = t1.certificate_id left join certificate_delivery_meta as t2 on t0.id = t2.certificate_id ), p1 as ( select t0.id as id from domains as t0 where t0.certificate_id in ( select id from p2 ) ) select t0.id as t0_id, t0.log_level as t0_log_level, t0.message as t0_message, t0.created_at as t0_created_at, t0.domain_id as t0_domain_id from domain_logs as t0 where t0.domain_id in ( select id from p1 ) order by t0.domain_id, t0.id"
                    }
                }
            }
        }
    }
}
```

Что видно в описании:

- `EntitySharedWindowReader` с запросом сертификатов встречается четыре раза — у `EntitySharedAdvanceReader` (`data`, он сдвигает строку) и у трёх `SerializeReader` (`t0`, `t1`, `t2`, они читают окно на ту же строку). Это один объект и один SQL-запрос: `explain()` описывает узел у каждого потребителя.
- `provider` — отдельный запрос под `PreloadReader`: он только наполняет реестр, в поток корня не попадает.
- `logs` соединяются слиянием: домены упорядочены по `id`, логи — по `domain_id`; `domains` над ними — хеш-соединение по `id` сертификата.
- У запросов доменов и логов есть `with p1 …`: цепочка предков повторяет запрос сертификатов (и доменов — для логов), даже без фильтров — сертификаты могут оказаться view или таблицей под RLS.
- Параметров у запросов нет: в `TREE` нет фильтров. С фильтром у `EntityScanReader` появляется ключ `parameters` (у дочерних запросов — и параметры предков, `p1_…`).

### 5. Выполнение

Исполнитель — дерево узлов-читателей по [модели Volcano](#модель-volcano). Каждый узел — `Executor\PullExecutorInterface`: `IteratorAggregate`, чей `getIterator()` отдаёт генератор, и `explain()`. Узел-родитель перебирает поток своих входов, поэтому выполнение — это перебор корня, а данные поднимаются от листьев (`EntityScanReader`) к корню. Запросы выполняются лениво, при первом обращении к генератору; всё дерево выполняется внутри `json_encode()` документа.

Узлы хранят состояние и **одноразовые**: дерево собирается на одно выполнение и повторно не выполняется. Второй перебор молча отдаёт пустой поток.

#### Узлы

| Узел | Поток | Что делает |
|---|---|---|
| `EntityScanReader(PDO, sql, parameters)` | — → строки | Выполняет запрос при первом обращении к генератору, отдаёт строки по одной. Именованные параметры привязывает `bindValue()` с типом по типу PHP (не `execute($массив)`: он передал бы `false` как `''`). |
| `ForeignDataScanReader(source, columns, conditions, order, arguments)` | — → строки | Лист для чужого источника: вызывает `select()` объекта источника (`Model\SelectForeignDataInterface`) с колонками, условиями и сортировкой клиента из узла плана и аргументами маршрута. |
| `SerializeReader(source, resource, columns)` | строки → `?ResourceRecord` | Строит ресурс из строки по описанию ресурса и записи `EntityScanNode::columns`; `null` — ресурса в строке нет (пустой `LEFT JOIN`). Реестра не знает. В деревьях без плана (`example/document.php`, `DocumentTreeTest`) запись колонок пишется руками. |
| `ManualSerializeReader(source, resource, columns)` | строки → `?ResourceRecord` | Наследник `SerializeReader` для ресурса, реализующего `Resource\SerializeInterface` (ручная сериализация): отдаёт строку «колонка модели → значение» методу ресурса вместо сборки по описанию; `NULL` в первичном ключе и ключи соединений — как у родителя. Ставит его `ReaderBuilder`, если класс ресурса реализует интерфейс; ресурс без интерфейса — `LogicException`. |
| `RegisterReader(source, registry)` | `?ResourceRecord` → `?ResourceRecord` | Стоит над каждым сериализатором: регистрирует ресурс в `ResourceRegistry`, для повторного `type:id` дальше идёт уже зарегистрированный объект; `null` проходит. Без него ресурс не попадёт в `included`. |
| `EntitySharedWindowReader(source)` | строки → строки | Раздаёт одну строку нескольким `SerializeReader`: каждый получает своё «окно» на текущую строку и не может её сдвинуть. |
| `EntitySharedAdvanceReader(data, source)` | ресурсы → ресурсы | Корень поддерева одного SQL: отдаёт ресурс наверх и сдвигает общий источник на следующую строку. |
| `EntitySharedJoinReader(outer, inner, name)` | ресурсы × ресурсы → ресурсы | Склеивает n-й элемент `outer` с n-м элементом `inner` (как `zip`) и пишет связь «к одному»: `outer.relationships[name] = inner` или `null`. |
| `HashNestJoinReader(outer, inner, outer_key, inner_key, name)` | ресурсы × ресурсы → ресурсы | Связь «ко многим»: читает `outer` целиком в хеш-таблицу, затем `inner` построчно дописывает в связь своего родителя; ребёнок без родителя пропускается. Блокирующий. |
| `HashOneJoinReader(outer, inner, outer_key, inner_key, name)` | ресурсы × ресурсы → ресурсы | Связь «к одному» между двумя потоками (одна из сторон — чужой источник): читает `outer` целиком в хеш-таблицу, каждому пишет `null`, затем связанные находят своего главного по ключу. Связанный без главного пропускается, второй связанный у одного главного — `UnexpectedValueException`. Блокирующий. |
| `HashJoinReader(outer, inner, outer_key, inner_key, name)` | ресурсы строки × ресурсы → ресурсы строки | Связь «ко многим» у 1-1 ресурса внутри общей строки: хеширует `inner` целиком, `outer` идёт потоком; на каждый элемент `outer` — ровно один элемент, `null` проходит как есть. |
| `MergeNestJoinReader(outer, inner, outer_key, inner_key, name)` | ресурсы × ресурсы → ресурсы | Связь «ко многим» слиянием двух потоков, отсортированных по ключу; порядок сам не проверяет. Не блокирует, хеш-таблицы не строит. |
| `AscendingKeyReader(source, key)` | ресурсы → ресурсы | Проверяет на лету, что ключи потока не убывают (повторы допустимы): вход inner слияния. Нарушение — `UnexpectedValueException` посреди потока; `null` проходит. В дереве по плану ставит `ReaderBuilder`, в ручном — тот, кто собирает дерево. |
| `UniqueAscendingKeyReader(source, key)` | ресурсы → ресурсы | Наследник `AscendingKeyReader` со строгой проверкой: повтор ключа — тоже нарушение. Вход outer слияния: ключ главного ресурса уникален. |
| `SortReader(source, key)` | ресурсы → ресурсы | Пересортировывает выход соединения по целочисленному ключу (для `MergeNestJoinReader`). Планировщик его пока не ставит. |
| `PreloadReader(source, preload)` | ресурсы → ресурсы | Пропускает `source`, затем дочитывает `preload`: его ресурсы попадают в реестр (справочник для связи по внешнему ключу). |

#### Одна строка — несколько ресурсов

Запрос сертификатов отдаёт сертификат, детали и доставку одной строкой. `EntitySharedWindowReader` раздаёт её трём `SerializeReader`, `EntitySharedJoinReader` склеивает их результаты по позиции, `EntitySharedAdvanceReader` сдвигает строку, когда наверх ушёл сертификат. Тройка работает только вместе и держится на правиле: каждая ветка за такт читает ровно одну строку. Поэтому отсутствие ресурса — это `yield null`, а не пропуск: доставки нет → `SerializeReader delivery` отдаёт `null` → у сертификата `"delivery": {"data": null}`. По тому же правилу `HashJoinReader` внутри строки отдаёт элемент на каждый элемент своего outer.

#### Связи между запросами

Ключи соединения задаются именами колонок модели: значение берётся через `ResourceRecord::getKey()`; `'id'` — id ресурса, остальные — служебные ключи (`keys`), которые `SerializeReader` кладёт в ресурс по записи `columns` и которые в JSON не выводятся. Ключи — только целые числа.

- `HashNestJoinReader domains`: таблица сертификатов по `id`, домены ищут родителя по `certificate_id`. Каждому сертификату сразу пишется пустая связь `domains: []`, дальше в неё дописываются домены в порядке `inner`.
- `MergeNestJoinReader logs`: домены и логи отсортированы по id домена, логи присоединяются за один совместный проход.
- Соединения только пишут связи и ничего не копируют: связанные ресурсы попадают в ответ через документ (см. [Документ](#6-документ)).
- Ребёнок без родителя пропускается: связь ему записать некому, а в документ он не попадёт. У запросов к базе такого ребёнка обычно нет — дочерний SQL повторяет условия родителя (цепочка предков); он появляется, если база изменилась между двумя запросами, и всегда возможен у чужого источника (`ForeignDataSource`), который условий родителя не получает. Тихий отказ: ошибка плана (неверный ключ связи) исключения не даёт — связи окажутся пустыми. `MergeNestJoinReader` после конца `outer` дочитывает `inner` до конца, чтобы закрыть его курсор.

#### Связь по внешнему ключу

`provider_id` лежит в строке сертификата, поэтому идентификатор провайдера известен без соединения: `provider` — публичный атрибут сертификата (`ManyToOne` по внешнему ключу), и `SerializeReader` пишет связь из своей строки — `{"id": "3", "type": "provider"}` или `{"data": null}` при `NULL`.

Без `include=provider` связь в ответе есть, а провайдера в `included` нет. С `include=provider` провайдеров достаточно загрузить в реестр — это делает `PreloadReader`; соединять ничего не нужно.

#### EXPLAIN

`explain()` описывает узел и его поддерево массивом, ничего не выполняя: класс узла, параметры и входы под именами параметров конструктора; у `SerializeReader` — класс ресурса (по плану — ещё алиас и `fields`), у `EntityScanReader` — SQL и параметры.

```php
$flow = (new ReaderBuilder($pdo, $container))->build($plan, new ResourceRegistry());
echo json_encode($flow->explain(), JSON_PRETTY_PRINT);
```

Полный вывод для запроса примера — в [Пример: `example/query-plan.php`](#пример-examplequery-planphp).

### 6. Документ

Ресурс в потоке — `Document\ResourceRecord`: `id`, `type`, `attributes`, `relationships` (ссылки `{id, type}`) и служебные `keys`. Объект изменяемый: соединения дописывают ему связи после создания.

`Document\ResourceRegistry` хранит один объект на `type:id` за выполнение. Его получают все `RegisterReader` дерева и документ.

`Document\Document(flow, registry)` собирается внутри `json_encode()`:

- `data` — все ресурсы потока корня по порядку;
- `included` — обход в ширину по связям от `data`: каждый identifier ищется в реестре, найденный ресурс добавляется и обходится дальше (сертификат → домен → лог). Каждый ресурс попадает в документ один раз.

Ресурс, до которого нельзя дойти по связям (провайдер справочника, на которого не ссылается ни один сертификат ответа), в документ не попадает. Ресурс, который не загружался (провайдер без `include`), остаётся ссылкой в `relationships`.

Фрагмент ответа (`php example/certificates.php --document`; тот же документ даёт дерево, собранное руками, `php example/document.php`):

```json
{
    "data": [
        {
            "id": "1",
            "type": "certificate",
            "attributes": {
                "code": "CERT-2026-00001",
                "nominal": "1000.00",
                "currency": "USD",
                "status": "EXPIRED",
                "created_at": "2026-03-29T21:01:47"
            },
            "relationships": {
                "provider": {"data": {"id": "3", "type": "provider"}},
                "detail": {"data": {"id": "1", "type": "detail"}},
                "delivery": {"data": {"id": "1", "type": "delivery"}},
                "domains": {"data": [{"id": "1", "type": "domain"}, {"id": "2", "type": "domain"}]}
            }
        }
    ],
    "included": [
        {
            "id": "3",
            "type": "provider",
            "attributes": {"name": "CertExpress", "website": null, "created_at": "2025-10-20T18:45:00"}
        },
        {
            "id": "1",
            "type": "detail",
            "attributes": {
                "buyer_email": "buyer1@example.com",
                "recipient_name": "Анна Каренина",
                "recipient_email": "recipient1@example.org",
                "greeting_text": "С днём рождения!",
                "design_template_id": 9
            }
        },
        {
            "id": "1",
            "type": "domain",
            "attributes": {"domain_name": "green1.net", "is_primary": true, "created_at": "2026-03-30T16:17:26"},
            "relationships": {"logs": {"data": []}}
        }
    ]
}
```

Пустая связь «к одному» — `"data": null`, «ко многим» — `"data": []`: так клиент отличает пустую связь от незагруженной.

## Запись (`insert`, `update`, `delete`)

Один конвейер для `POST`, `PATCH` и `DELETE`: документ JSON:API → парсер запроса (`Parser\Insert\InsertDocumentParser`, `Parser\Update\UpdateDocumentParser`, `Parser\Delete\DeleteDocumentParser`, у каждого метод `parse()`; общая часть — абстрактный `Parser\Write\WriteDocumentParser`) → дерево операций → `Plan\Write\WritePlanner` (план) → `Executor\Write\WriterBuilder` → дерево исполнителей (push) → вызовы методов ресурсов, которые пишут в базу. Примеры — `example/patch-document.php` (девять сценариев: все три запроса, вложенный маршрут, замена связей) и `example/resource-methods.php` (ресурс пишет себя через UseCase приложения); пошаговый разбор `PATCH` с диаграммами — `example/patch-document.md`. Тесты — `test/Parser/Write/`, `test/Plan/Write/`, `test/Executor/Write/`, `test/ReplaceJoin/`.

**`INSERT`, `UPDATE` и `DELETE` библиотека не генерирует.** В приложении запись в базу выполняют сервисы и репозитории — там живёт бизнес-логика, и повторять её SQL-генератором библиотека не берётся. Её часть работы — всё вокруг записи: проверить документ, разложить его на операции над ресурсами, выстроить порядок (владелец раньше детей, цель новой ссылки раньше владельца), передать детям ключи владельца, найти детей, которых клиент не назвал, проверить принадлежность и перевести отказы в ответы клиенту. Саму операцию над ресурсом выполняет его метод: `insert()`, `update()` или `delete()`. Запросы самой библиотеки при записи — только чтение: родитель вложенного маршрута, дети владельца при записи списка, текущий ребёнок заменяемой связи «к одному», оставленный ребёнок, принадлежность цели ссылки.

```php
// POST: создаётся ресурс первого узла схемы без id; результат — список корней. Схема называет связи, которые
// документ может нести (здесь — домены)
$schema = new Schema(
    resource: CertificateResource::class,
    relationships: ['domains' => new Schema(resource: DomainResource::class)],
);
$statements = new InsertDocumentParser()->parse(document: $body, schema: $schema);
// PATCH и DELETE: ресурс и его id — последний узел схемы с id; id строкой из адреса проверяет getCanonicalId()
$schema = new Schema(
    resource: CertificateResource::class,
    relationships: ['domains' => new Schema(resource: DomainResource::class)],
    id: Schema::getCanonicalId(resource: CertificateResource::class, id: $id),
);
$statements = [new UpdateDocumentParser()->parse(document: $body, schema: $schema)];   // PATCH
$statements = [new DeleteDocumentParser()->parse(schema: $schema)];                    // DELETE
// InvalidDocumentException: 400 / 403 / 409 с JSON Pointer, до первого запроса в базу

$plan = new WritePlanner()->plan(resource: CertificateResource::class, statements: $statements);
$pdo->beginTransaction();
$builder = new WriterBuilder(pdo: $pdo, lock: true, container: $container);   // $container — PSR-11 контейнер приложения
$keys = $builder->getRoot(plan: $plan, statements: $statements)->execute();                 // ключи корней
$pdo->commit();                                    // WriteNotFoundException (404) — откатить
```

Ответ: `POST` одного ресурса — `201 Created` + `Location` + `{data: {type, id}}`, списка — `201` без `Location`, `data` — идентификаторы в порядке запроса; `PATCH` и `DELETE` — `204 No Content`. Документ после записи не перечитывается: свежие данные клиент берёт через `GET`. Ответ, контроллер и транзакция — забота вызывающего.

**Что можно делать — решает ресурс, интерфейсом.** `Resource\InsertInterface` (`insert(InsertOperation $operation, array $link): array`), `Resource\UpdateInterface` (`update(UpdateOperation $operation, array $link): array`) и `Resource\DeleteInterface` (`delete(DeleteOperation $operation, array $link): array`) — и разрешение, и способ: ресурс, который реализует интерфейс, можно создавать, изменять или удалять, и делает это только его метод. Ресурс без этих интерфейсов только читается; чтение — свойство любого ресурса. Маски разрешённых методов у ресурса нет. Парсер проверяет разрешение (`AbstractResource::isMethodAllowed()`) до первого запроса, нет интерфейса — 403: вставка — `InsertInterface` (и корень, и новый ребёнок по `lid` в документе `PATCH`); изменение (корень `PATCH`, даже если меняются только связи; ребёнок `{id}` + ресурс в `included`) — `UpdateInterface`; удаление и замена to-one — `DeleteInterface` у цели, по форме документа. Список to-many над детьми без `DeleteInterface` парсер не отклоняет: неполный список (он удалил бы неназванного ребёнка) отклоняет исполнение — тоже 403 (`WriteForbiddenException`), потому что полон ли список, видно только по базе. Сослаться на существующую запись `{type, id}` и назвать ребёнка `{id}` без ресурса в `included` можно у любого ресурса (`provider` у сертификата). Запретить клиенту операцию, для которой у ресурса есть метод, библиотеке нечем: права пользователя и ограничения точки входа — дело приложения и схемы адреса. У сущностей таких флагов нет; запрет писать колонку — `mode` READ атрибута.

**Что обязательно прислать — тоже решает ресурс.** Параметр атрибута `required` и параметр связи `required` — маска битов `AbstractResource::INSERT` и `UPDATE` (называть можно только операцию, интерфейс которой ресурс реализует): `required: self::INSERT` — атрибут нужен у каждого нового ресурса (корень `POST` и новый ресурс по `lid`), `self::INSERT | self::UPDATE` — ещё и в каждом изменении (корень `PATCH`, ребёнок `{id}` + ресурс в `included`). Атрибут должен быть в документе, причём у нового ресурса со значением: `null` при вставке отклоняется, даже если атрибут `nullable` (в изменении `null` разрешает `nullable` — так обязательное при вставке потом можно обнулить); связь — прислана непустой. Парсер проверяет это по форме документа до первого запроса, для каждого ресурса отдельно, включая `included`; нарушение — 400 с указателем (`attribute name of station is required`, `/data/attributes`). Обязательное только при вставке потом можно не присылать, обнулить или удалить: правило говорит, что нужно прислать в запросе, а не каким объект обязан оставаться. Требования, которые зависят от точки входа, — будущая схема ограничений.

**Входной документ.** Новые связанные ресурсы передаются в `included` (нестандартный sideposting) и названы `lid` (JSON:API 1.1); `data` у `POST` может быть списком (несколько корней). Список связи to-many — её полный состав; что сделать с ребёнком, говорит форма элемента:

```php
['data' => ['type' => 'certificate', 'id' => '1',
    'attributes' => ['nominal' => '2500.00', 'recipient_name' => null],           // null — стереть значение  
    'relationships' => [
        'provider' => ['data' => ['type' => 'provider', 'id' => '2']],            // внешний ключ: только существующий
        'delivery' => ['data' => ['type' => 'delivery', 'lid' => 'del1']],        // to-one: заменить новой
        'domains'  => ['data' => [
            ['type' => 'domain', 'id' => '1'],                                    // оставить как есть
            ['type' => 'domain', 'id' => '3'],                                    // есть в included — изменить
            ['type' => 'domain', 'lid' => 'd1'],                                  // новый, из included
        ]],                                                                       // домен 2 не назван — удалить
    ]],
 'included' => [
    ['type' => 'domain', 'id' => '3', 'attributes' => ['is_primary' => true]],
    ['type' => 'domain', 'lid' => 'd1', 'attributes' => ['domain_name' => 'example.com']],
    ['type' => 'delivery', 'lid' => 'del1', 'attributes' => ['delivery_channel' => 'SMS']],
 ]]
```

| элемент связи to-many | операция |
|---|---|
| `{type, lid}` + ресурс в `included` | вставить нового ребёнка (`InsertOperation`) |
| `{type, id}` + ресурс в `included` | изменить своего ребёнка (`UpdateOperation`) |
| `{type, id}` | оставить, только проверить принадлежность (`KeepOperation`) |
| ребёнок владельца не назван | удалить ребёнка — операции в документе нет, неназванных находит исполнение по базе |

Список связи to-many — всегда её полный состав, стандартная полная замена JSON:API. Отсюда все случаи: удалить ребёнка — прислать список без него; добавить — назвать в списке с `lid`; изменить — назвать и положить ресурс в `included`; убрать всех — пустой список; не трогать связь — не присылать её. Пометок операции у элементов нет: `meta.op` в идентификаторе — 400. Цена правила: изменить состав, не перечисляя всех детей, нельзя.

Что происходит с неназванным ребёнком, зависит от ресурса детей:

| ресурс детей | неназванный ребёнок владельца |
|---|---|
| реализует `DeleteInterface` | удаляется методом `delete()` ресурса — по вызову на ребёнка |
| не реализует | отказ 403 (`WriteForbiddenException`): список обязан назвать всех детей владельца |

Названный ребёнок, который владельцу не принадлежит (чужой или несуществующий), — 404 до любого удаления и изменения. Связь to-one по владению — по форме: `{lid}` + included — заменить (текущего удаляет `delete()` его ресурса), `{id}` + included — изменить, `{id}` — проверить, `null` — удалить текущего. Связи нет в документе — её детей не трогают. Создаются корень, его потомки по владению и новые цели ссылок `OneToOne` новых ресурсов (см. ниже «Создание цели ссылки вместе с владельцем»); в остальном связь по внешнему ключу принимает только `{type, id}` существующего ресурса или `null`.

#### Изменение цели ссылки через владельца

У связи по внешнему ключу ключ лежит у самого ресурса, и обычно это только ссылка: `{type, id}` существующего ресурса или `null`. Связь класса `OneToOne` — исключение: цель у владельца одна, и её можно изменить тем же документом. Пример — аккаунт и его сотрудник, которых связывает таблица-посредник (`account_credential.account_id`, `.employee_id`):

```php
// AccountResource: модель account LEFT JOIN account_credential, связь — от колонки присоединённой сущности
'employee' => new OneToOne(
    resource: EmployeeResource::class,
    relation: [AccountCredentialEntity::EMPLOYEE_ID, EmployeeEntity::ID],
),
```

```
PATCH /accounts/101
{"data": {"type": "account", "id": "101", "attributes": {"week_start": 3},
          "relationships": {"employee": {"data": {"type": "employee", "id": "1"}}}},
 "included": [{"type": "employee", "id": "1", "attributes": {"first_name": "Anna"}}]}
```

| связь по внешнему ключу в изменяемом ресурсе | что происходит |
|---|---|
| `{type, id}` без ресурса в `included` | ссылка: лежит в `references` операции, колонку ключа пишет метод ресурса |
| `{type, id}` + ресурс в `included`, связь `OneToOne` | изменение цели (`UpdateOperation` в `relationships`); сама ссылка не записывается |
| `{type, id}` + ресурс в `included`, связь `ManyToOne` | 400: ресурс `included` не использован — на справочник ссылаются многие |
| `null` | снять ссылку: `null` в `references` операции |

Выполнение — два узла плана, написанные под эту операцию (`Plan\Update`):

```
EntityThrowIfNotRelatedNode account.employee_id = employee.id     проверка, до любых изменений
  UpdateReferenceJoinNode employee
    1. owner:  место account   — изменение аккаунта
    2. target: место employee  — изменение сотрудника
```

- **Проверка** — один запрос библиотеки по модели ресурса-владельца: `select t0.id from account as t0 left join account_credential as t0_1 on … where t0.id = :id and t0_1.employee_id = :key`. Оба id известны из запроса клиента, поэтому проверка стоит первой. Строки нет — 404 `employee 2 is not related to account 101` (`WriteNotFoundException` с типом и id цели), в базе ничего не изменено. Таблицу-посредника библиотека берёт из модели ресурса (`getModel()`).
- **Изменения** — ресурс места, затем цель; привязки между ними нет (`$link` цели пуст), ключей друг от друга им не нужно. Каждый пишет себя своим `update()`: метод и use case о связи ничего не знают — ни проверять цель, ни возвращать колонку ссылки не надо.

Ограничения: в новом ресурсе (`POST`, ребёнок `lid`) цель через такую связь не изменяется — там её можно создать (следующий раздел); удалить цель через связь нельзя; ресурс-владелец — над сущностями (проверке нужен SQL его модели; над чужим источником связь остаётся ссылкой); отказ проверки не различает «владельца нет» и «он ссылается на другую цель»; строка при проверке не блокируется; если цель сама изменяет дальше свою цель, та проверка выполнится уже после изменения первого владельца. Тесты — `test/ReferenceUpdate/ReferenceUpdateTest.php`.

**Создание цели ссылки вместе с владельцем.** Ресурс можно создать одним документом вместе с новым ресурсом, на который он ссылается, хотя ключ связи лежит на стороне самого ресурса, а не цели. Только в новом ресурсе (корень `POST`, ресурс `included` с `lid`) и только для связи класса `OneToOne`:

```
POST /accounts
{
  "data": {
    "type": "account",
    "attributes": {"time_zone": "Europe/Riga"},
    "relationships": {"employee": {"data": {"type": "employee", "lid": "e1"}}}
  },
  "included": [
    {"type": "employee", "lid": "e1", "attributes": {"name": "Ivan"},
     "relationships": {"driver": {"data": {"type": "driver", "lid": "d1"}}}},
    {"type": "driver", "lid": "d1", "attributes": {"license": "AB123456"}}
  ]
}
```

| Что прислано в связи-ссылке нового ресурса | Что это значит |
|---|---|
| `{type, id}` | ссылка на существующий ресурс |
| `{type, lid}` + ресурс в `included`, связь `OneToOne` | создание цели (`InsertOperation` в `relationships`); цель реализует `InsertInterface`, иначе 403 |
| `{type, lid}`, связь `ManyToOne` | 400: на справочник ссылаются многие, попутно его не создают |
| `null` | без ссылки |

Выполнение — узел плана под эту операцию (`Plan\Insert\InsertReferenceJoinNode`), порядок обратный связи по владению:

```
InsertReferenceJoinNode employee [account.employee_id ← employee.id]
  1. target: место employee со своими детьми  — сотрудник, затем его водитель
  2. owner:  место account со своими детьми   — аккаунт получает ссылку employee = id сотрудника
```

- **Цель пишется первой**, со всем, что у неё по владению; привязки у неё нет (`$link` пуст).
- **Ресурс-владелец получает новую цель обычной ссылкой**: исполнитель (`InsertReferenceJoinWriter`) отдаёт ему копию операции, где связь лежит в `references` с идентификатором созданной цели, а операции цели в `relationships` нет. Его `insert()` — один и тот же для существующей цели и для только что созданной; `hasChildren()` для этой связи в его `insert()` — `false`.
- Наверх идут ключи владельца.

Ограничения: в изменяемом ресурсе (`PATCH`) `lid` у ссылки — 400 (прежняя цель осталась бы без владельца); отказ владельца (значение, правило его `insert()`, ограничение базы) приходит, когда цель и её дети уже записаны, — их отменяет откат транзакции вызывающего, внешние действия метода цели откат не вернёт; идентификатор созданной цели клиент из ответа не узнаёт; два ресурса, которым нужны ключи друг друга, так не создать; вставка и изменение цели одной связи в одном месте вместе не планируются. Тесты — `test/ReferenceInsert/ReferenceInsertTest.php`.

**Парсер** (общая часть — `WriteDocumentParser`) проверяет весь документ до первого запроса и сразу выдаёт **дерево операций**: `InsertOperation`, `UpdateOperation`, `KeepOperation`, `DeleteOperation` (вид операции — класс), связь по владению — `RelationshipOperation(replace, children)`, имя ресурса — `PersistentIdentity` (`id`) или `LocalIdentity` (`lid`). Каждый ресурс `included` использован ровно один раз (у ресурса один родитель, циклов нет); дети связи уже в порядке выполнения: оставленные и изменённые, затем вставки; удаление неназванных исполнение делает раньше — освобождённое значение уникальной колонки можно занять новым ребёнком в том же запросе. `included` и место в документе дальше парсера не идут. Ошибки — `InvalidDocumentException` со статусом 400 (форма документа), 403 (ресурс не реализует интерфейс операции, клиентский `id`) или 409 (`type`/`id` не совпали с маршрутом) и JSON Pointer. Значения атрибутов парсер не проверяет — ни тип, ни форму (составное значение проходит как есть): их читает метод ресурса методами `AttributeValues`; исключение — атрибут с [классом значения](#класс-значения), объект которого парсер строит сам. Есть ли у операции дети в названной связи — операции связанных ресурсов, — отвечает `WriteOperation::hasChildren(name)` (связь, которой нет в документе или которая прислана пустой, и ссылка на существующий ресурс детей не дают).

**Планировщик** (`WritePlanner::plan(resource, statements, schema)`) строит план по форме дерева операций, как план SELECT — по дереву запроса. Место — ресурс и все его операции в одной позиции дерева (корни; все дети одной связи). План — неизменяемые узлы:

- `WriteOperationNode(resource, add, update, keep, remove)` — развилка места с ветвями только тех операций, что в нём встретились. Ветви `add`, `update`, `remove` — листья `ManualInsertResourceNode`, `ManualUpdateResourceNode`, `ManualDeleteResourceNode(resource)`: операцию выполняет метод ресурса, под листом нет ни таблиц, ни источника. Ветвь `keep` — `KeepEntityNode`: оставленного ребёнка (`KeepOperation`) только ищет запрос библиотеки;
- `WriteLinkedKeyNode(key, input)` — сторож над ветвью `update`, `keep` или `remove` места, у ресурса которого первичный ключ — сама колонка связи с родителем (`delivery.certificate_id`): id операции сверяется с ключом родителя до вызова метода и до запроса;
- колонки связи места (`relation[1]` связи или вложенного маршрута) приходят методу ресурса в `$link`; для ветвей `add`, `update` и `remove` планировщик их не проверяет — принадлежность родителю проверяет метод. Для ветви `keep` колонка связи должна лежать в главной таблице ресурса, иначе `LogicException` при построении плана, исполнитель проверку не повторяет;
- `WriteJoinNode(name, relation, parent, child)` — связь по владению: владелец — `parent`, место детей — `child`; связи одного владельца — левый глубокий список в **порядке объявления** в `getRelationships()`: зависимую связь объявляют позже (`delivery` после `detail`, потому что `certificate_delivery_meta` ссылается на `certificate_details`; сущности такую ссылку не описывают);
- `EntityManualReplaceJoinNode`, `EntityThrowIfUnlistedJoinNode(name, relation, resource, parent, child)` — связь «один ко многим» у владельца, который уже есть в базе (общий предок — `AbstractEntityReplaceJoinNode`): один узел и передаёт детей, и приводит состав связи к списку. Какой из двух — по ресурсу детей (таблица выше). `child` — место изменяемых и новых детей; оставленные в него не уходят. У `EntityThrowIfUnlistedJoinNode` места нет, если отправлять нечего; у `EntityManualReplaceJoinNode` оно есть всегда и с ветвью `remove`: операции удаления неназванных детей создаёт исполнитель. У `POST` и у вставленного ребёнка с его детьми остаётся `WriteJoinNode`: детей в базе у нового владельца нет;
- `EntityManualReplaceNode(name, relation, child_resource, input)` — замена связи «к одному» (`lid`, `null`): текущего ребёнка находит запрос библиотеки, удаляет `delete()` его ресурса. Стоит под узлом связи как его `parent`, а при `null` — без узла связи; у `POST` его не бывает;
- `WriteRootNode(input, route)` — корень; `route` — `EntityRouteParentNode` вложенного маршрута: предки ресурса точки входа с их id из адреса, от ближайшего;
- уровня таблиц в плане нет: таблицы модели ресурса и порядок их записи — дело его метода.

В плане только форма: значений и id в нём нет, один план годится для любого запроса той же формы. Какая ветвь развилки и выполнять ли замену у конкретного элемента — говорят данные (класс операции, `RelationshipOperation::$replace`).

**Дерево исполнителей** — суффикс `…Writer` (у чтения — `…Reader`, `…Node` остаётся за планом); узел плана и исполнитель соответствуют по основе имени, собирает `WriterBuilder`. Все исполнители — уровня ресурсов (`PushExecutorInterface`, `push(WriteOperation $operation, array $link): array`):

- связи — `WriteJoinWriter` выполняет владельца (`parent`) и отправляет его детей в `child` с колонкой связи из ключей владельца. Исполнители связи «один ко многим» (`AbstractEntityReplaceJoinWriter` и два наследника) после владельца одним запросом читают его детей (`SELECT <pk> … WHERE <колонка связи> = :parent_key ORDER BY <pk> FOR UPDATE`), сверяют со списком (названного нет среди них — 404, до любого удаления и изменения) и поступают с неназванными по своему правилу: `EntityManualReplaceJoinWriter` на каждого отправляет `DeleteOperation` в место ребёнка — удаляет его `delete()` ресурса, вызов на ребёнка, пустые ключи — 404; `EntityThrowIfUnlistedJoinWriter` отказывает (403). Затем в `child` уходят изменяемые и новые — оставленный ребёнок своего запроса не получает. `EntityManualReplaceWriter` при замене связи «к одному» находит текущего ребёнка одним `SELECT` и передаёт его в `delete()` ресурса ребёнка; ребёнка нет или метод вернул пустые ключи — не ошибка;
- развилка места — `WriteOperationWriter` выбирает ветвь по классу операции; пустые ключи у изменения, поиска и удаления — `WriteNotFoundException` (404, ресурс в `meta`: `{type, id}`). Она же переводит исключения метода ресурса в отказы клиенту: `InvalidAttributeException` → `WriteInvalidAttributeException` (400), `InvalidOperationException` → `WriteInvalidOperationException` (400), `PDOException` нарушения ограничения базы → `WriteConstraintException` (внешний ключ при вставке и изменении — 404, при удалении — 409; уникальность — 409; `NOT NULL` и `CHECK` — 400). Другой `PDOException` уходит наверх как есть;
- листья записи — `ManualInsertResourceWriter`, `ManualUpdateResourceWriter`, `ManualDeleteResourceWriter`: операция и колонки связи уходят в `insert()`, `update()` или `delete()` ресурса (объект ресурса — из контейнера), обратно — ключи. Библиотека проверяет только ответ: в непустых ключах есть первичный ключ ресурса, иначе `LogicException`;
- `WriteLinkedKeyWriter` — сторож ветви: id операции не равен ключу родителя — пустые ключи без вызова метода и без запроса;
- поиск без изменения — `KeepEntityWriter`: один `SELECT` главной таблицы по первичному ключу и колонкам связи (с условием сущности), единственная ветвь места, которую выполняет запрос библиотеки;
- запросы библиотеки (все — чтение, SQL через pg_builder) выполняет `StatementRunner`: кроме названных — родитель вложенного маршрута (`EntityRouteParentWriter`) и принадлежность цели ссылки (`EntityThrowIfNotRelatedWriter`).

Ключи возвращаются из `push()` наверх, общего контекста нет. Колонки связи с родителем приходят методу ресурса в `$link`: при изменении и удалении ребёнка он ищет строку по id и этим колонкам, чужой ребёнок не находится — пустые ключи, 404. `WriteRootWriter` отправляет в дерево каждый корень и возвращает их ключи; транзакцию открывает вызывающий.

**Что берёт на себя метод ресурса** — библиотека этого не делает и не проверяет:

- **таблицы модели** — все и в нужном порядке; потомков при удалении — сам или каскадом базы (`ON DELETE CASCADE`);
- **значения** — атрибуты читаются из операции методами `AttributeValues` (`getString()`, `getInt()`, `getDate()`…): они проверяют тип и бросают `InvalidAttributeException` (400); ссылки по внешнему ключу — в `$operation->references`. Писать надо только присланное (`has()`): присутствие имени, а не значение, говорит, что колонку трогать. Колонку `json` собирает сам метод (`json_encode()`), составной атрибут раскладывает по колонкам он же;
- **условие сущности** (`getCondition()`) — в `WHERE` своих `UPDATE` и `DELETE`; колонки условия новой строки;
- **принадлежность родителю** — при вставке записать колонки `$link`, при изменении и удалении искать строку по id **и** колонкам `$link`; чужая строка — «не найдено» (пустые ключи);
- **«не изменилось» против «строки нет»** — если строка есть, ключи возвращаются и тогда, когда менять нечего. `update()` вызывается и для операции без атрибутов (меняются только связи по владению): ресурс надо найти и вернуть ключи;
- **ответ** — первичный ключ и колонки, по которым привязываются дети ресурса. Пустой ответ у изменения и удаления — «не найдено» (404).

Метод вызывается на экземпляре ресурса из контейнера зависимостей — ему доступны сервисы приложения из конструктора; один объект служит всем операциям, состояния между вызовами нет. Пример — `example/resource-methods.php`. Ресурсам примеров и фикстурам тестов над одной таблицей простой SQL даёт помощник `Example\Database\MainTableWriter` (трейты `InsertsMainTable`, `UpdatesMainTable`, `DeletesMainTable`, `WithConnection`) — он не часть библиотеки: в приложении это делают его сервисы и репозитории.

**Вложенный маршрут.** Ресурс к существующему родителю создаётся по маршруту, а не по связи в документе: `POST /certificates/1/domains` — `WritePlanner::plan(DomainResource::class, $statements, schema: $schema)` кладёт в план `EntityRouteParentNode`. Схема — тот же объект `Schema`, что получил парсер и что получает планировщик чтения (см. [Схема адреса: пути и значения](#схема-адреса-пути-и-значения)): узлы схемы от дальнего предка до ресурса точки входа с их id из адреса; связь соседних узлов названа в схеме. `EntityRouteParentWriter` один раз, до первой записи, проверяет, что родитель есть (`SELECT … FOR KEY SHARE` на PostgreSQL, флаг `lock`; нет — 404), и даёт каждому корню колонку связи — метод ресурса получает её в `$link`. Путь из нескольких предков (`/sensors/5/calibrations/50/points`) проверяется тем же одним запросом: предок родителя — вложенным условием `… AND sensor_id IN (SELECT id FROM sensors WHERE id = :id_1)`; какое звено не сошлось, не выясняется — 404 называет родителя. Адрес ресурса (`PATCH /certificates/1/domains/2`) называет и сам ресурс: его id из той же схемы берёт парсер, так что id операции и id адреса разойтись не могут; планировщик берёт из схемы только предков. `FOR KEY SHARE` требует у роли права `UPDATE` на таблицу родителя: сущность таблицы, на которую его нет, объявляет над классом `#[Entity(lock: RowLock::None)]` — её строка проверяется обычным `SELECT`, без блокировки; сущность без атрибута блокируется (`RowLock::ForUpdate` — значение по умолчанию; у строки родителя это `FOR KEY SHARE`). Флаг `lock: false` сборщика выключает блокировку родителя у всех сущностей (SQLite). Тот же параметр сущности управляет вторым запросом с блокировкой — чтением детей владельца при записи списка связи «один ко многим» (`SELECT … FOR UPDATE`): у сущности детей с `RowLock::None` дети читаются обычным `SELECT`, сверка списка и отказы остаются, но другой запрос может изменить или удалить ребёнка между чтением и записью; флаг сборщика на этот запрос не действует. Транзакцию и её уровень изоляции задаёт вызывающий; блокировку строки уровень изоляции не заменяет. Своя связь `certificate` у `DomainResource` не нужна (она попала бы в `fields` по умолчанию и изменила бы документ SELECT).

Дерево исполнителей `PATCH` из примера выше:

```
EntityManualReplaceJoinWriter domains [id, certificate_id]      select id … for update; домен 2 не назван — DeleteOperation в child
├─ parent: WriteJoinWriter delivery [id, certificate_id]
│  ├─ parent: EntityManualReplaceWriter delivery                select текущей доставки; её удаляет delete() DeliveryResource
│  │  └─ input: WriteOperationWriter CertificateWithDetailResource
│  │     └─ update: ManualUpdateResourceWriter                  update() ресурса: обе таблицы модели
│  └─ child: WriteOperationWriter DeliveryResource
│     └─ add: ManualInsertResourceWriter                        insert(): новая доставка
└─ child: WriteOperationWriter DomainResource
   ├─ add:    ManualInsertResourceWriter                        insert(): домен d1
   ├─ update: ManualUpdateResourceWriter                        update(): домен 3
   └─ remove: ManualDeleteResourceWriter                        delete(): домен 2
```

**Чужие источники.** Ресурс над чужим источником (`Model\ForeignDataSource`) пишется так же, как любой другой, — методами `insert()`, `update()`, `delete()`; вызывать ли при этом источник, решает метод. Узлов плана, исполнителей и интерфейсов записи для источника в библиотеке нет, аргументов маршрута `WriterBuilder::getRoot(plan, statements)` не принимает. Вид источника важен только там, где библиотека читает сама: оставленный ребёнок `{id}`, список связи «один ко многим» у существующего владельца и замена связи «к одному» над детьми из чужого источника, изменение цели ссылки через владельца над чужим источником — `LogicException` при планировании; вложенный маршрут с чужим источником на любой стороне отклоняет схема. Подробнее — в разделе [Сущность](#сущность).

**Условие сущности.** Условие (`getCondition()`) библиотека ставит только в свои запросы — чтение и проверки записи (оставленный ребёнок, дети владельца, текущий ребёнок заменяемой связи, родитель маршрута, цель ссылки). В `WHERE` изменения и удаления его ставит метод ресурса; колонки условия новой строки заполняет он же или значение по умолчанию базы. Метод, который условие забыл, изменит или удалит строку той же таблицы вне сущности — библиотека этого не заметит.

**Не делается:** `INSERT`, `UPDATE` и `DELETE` библиотека не строит; значения атрибутов парсер не проверяет (кроме класса значения); цель связи по внешнему ключу до запроса не проверяется (несуществующая — нарушение внешнего ключа базы в запросе метода ресурса: `WriteConstraintException`, 404; удаление того, на что ещё ссылаются, — 409); SQL-ошибки метода, которые приложение само перевело в свои исключения, библиотека не видит; многие-ко-многим нет; перенос существующего ребёнка к другому родителю не поддерживается.

## Описание данных

Описание данных делится на две части (схема endpoint'а, третья часть, пока убрана):

- **Сущность** (`Model\DatabaseEntitySource`, слой `src/Model`; наследник `Model\DataSource` — общего описания табличной структуры) описывает одну таблицу: колонки, их типы, первичный и уникальные ключи, внешние ключи. О JSON:API она не знает: ресурсы собирают из сущностей свою модель данных, а запись берёт из них только то, что нужно её запросам-проверкам: главную таблицу, первичный ключ, колонку связи и условие сущности (см. [Запись](#запись-insert-update-delete)). Строки таблиц пишут методы ресурсов.
- **Класс ресурса** описывает JSON:API ресурс: `type`, атрибуты, первичный ключ, связи с другими ресурсами, модель данных (из каких сущностей ресурс читается). Он не зависит от endpoint'а: endpoint называет корневой ресурс, а всё, что объявлено в ресурсах, доступно клиенту.

### Сущность

Слой `src/Model` (`Ggs\JsonApiEngine\Model`) — описание таблиц и моделей данных поверх них: `DataSource`, `DatabaseEntitySource`, `ForeignDataSource`, `MetadataInterface`, `NamedConstants`, `Join`/`LeftJoin`/`InnerJoin`, `ModelTree`. Раньше это была отдельная библиотека `ggs/data-model`. Слой не знает о ресурсах, плане и JSON:API: зависимости идут только к нему, не от него.

PHP-класс, унаследованный от `Model\DatabaseEntitySource`, по одному на таблицу (`example/Entity/`). В нём только константы: `TABLE` и по строковой константе на колонку, над каждой — её описание PHP-атрибутом `#[EntityAttribute(…)]`.

`TABLE` — имя таблицы списком частей: `['certificate_details']`, со схемой — `['billing', 'certificate_details']` (допустимо до трёх частей: база, схема, таблица). Каждая часть — отдельный идентификатор SQL, библиотека передаёт их в свои запросы как есть: `new QualifiedName(...$entity::TABLE)`; имя одной строкой для сообщений и `explain()` — `getTableName()`. Тесты — `test/SchemaTable/SchemaTableTest.php`.

`DatabaseEntitySource` наследует `Model\DataSource` — базовый класс источника данных. `DataSource` описывает только табличную структуру (колонки, первичный и уникальные ключи, `validate()`) и не говорит, где лежат данные; `DatabaseEntitySource` добавляет таблицу БД: `TABLE` и параметр `column` (имя колонки в БД). Второй вид источника — чужой: он наследует `Model\ForeignDataSource` и читает данные своим кодом. Классы, которые работают только с одним видом, называются по нему: `Entity…` (`EntityScanNode`, `KeepEntityWriter`) и `ForeignData…` (`ForeignDataScanReader`); без приставки — те, кому вид источника безразличен (`HashNestJoinNode`, `SerializeReader`). Чужой источник может быть только моделью целиком: в `Join` допускаются одни сущности, `ModelTree::getFrom()` для него бросает `LogicException`, `getRootEntity()` возвращает null (`getRootDataSource()` — сам источник). Чтение чужих источников — в `src`. Источник реализует `Model\SelectForeignDataInterface` (`select(columns, conditions, order, arguments)` и статический `getReadOrientation()` — порядок, в котором он отдаёт строки). В плане ресурс над ним — отдельный лист `ForeignDataScanNode`:

- связь 1-1 с чужим источником не входит в общую строку SQL: шаг `separate` делает её `HashOneJoinNode`;
- условий родителя источник не получает, и запрос ребёнка под ним тоже: цепочка предков на чужом источнике обрывается. Лишних связанных пропускает соединение;
- слияние (`MergeNestJoinNode`) выбирается, только если ключ связи — первая колонка ориентации чтения источника и клиент не задал сортировку;
- объект источника `ReaderBuilder` берёт из контейнера зависимостей; аргументы маршрута (`execute(plan, arguments)`) передаются каждому чужому источнику как есть;
- связь 1-1 с чужим источником у ресурса внутри общей строки не поддержана — `LogicException` при планировании.

Записи у чужого источника в библиотеке нет: ни интерфейсов записи источника, ни узлов плана, ни исполнителей. Ресурс над чужим источником пишется, как любой другой, — методами `insert()`, `update()`, `delete()` (`Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface`) и в них сам вызывает источник, который получает через конструктор. Место ресурса в дереве записи то же: лист с вызовом метода.

- Библиотека при записи читает сама только сущности, поэтому над ресурсом чужого источника не планируются (`LogicException`): оставленный ребёнок `{id}` (ветвь `keep`), связь «один ко многим» у существующего владельца и замена связи «к одному» над такими детьми, изменение цели ссылки через такого владельца; вложенный маршрут с чужим источником на любой стороне отклоняет схема. Следствие: детей над чужим источником через существующего владельца не записать — их пишут через нового владельца или своим адресом.
- Аргументов маршрута у записи нет: id предков вложенного маршрута лежат в плане, остальное приложение передаёт своим сервисам само.
- Транзакции у чужого источника нет: откат базы его запись не вернёт.

Пример: `example/source-document.php` (источники в памяти; ресурс `note` вызывает источник из своих методов записи). Если данные лежат в той же базе и отличаются только значением колонки, чужой источник не нужен: это условие сущности (`getCondition()`, см. [Сущность](#сущность)) — так устроен `example/user-profile.php`.

```php
final class CertificateDetailsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificate_details'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING)]
    public const string BUYER_EMAIL = 'buyer_email';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string RECIPIENT_NAME = 'recipient_name';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string RECIPIENT_EMAIL = 'recipient_email';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string GREETING_TEXT = 'greeting_text';

    #[EntityAttribute(type: self::INT, nullable: true)]
    public const string DESIGN_TEMPLATE_ID = 'design_template_id';
}
```

- **Константа — колонка ресурса, объявленная один раз.** Значение константы — имя колонки, атрибут `#[EntityAttribute]` над ней (`Model\EntityAttribute`, пишется одной строкой) — её описание. На константу ссылаются `column` в `#[ResourceAttribute]` ресурса, `relation` в `getModel()` и в связях. Колонка таблицы в БД задаётся параметром `column`, если отличается. Порядок колонок — порядок объявления констант.
- **Одно ограничение на колонку.** `certificate_details.certificate_id` — и первичный, и внешний ключ; записано `PRIMARY`, а связь с сертификатом задаётся в ресурсе.
- **Типы.** `DECIMAL` в словаре типов нет: `certificates.nominal` описан `STRING`, чтобы не терять точность денежной суммы.

Параметры `#[EntityAttribute]`:

| Параметр     | Обязательный | Описание |
|--------------|--------------|----------|
| `column`     | нет          | Колонка таблицы в БД. По умолчанию совпадает с именем. |
| `type`       | да           | Тип значения: `INT`, `FLOAT`, `STRING`, `BOOL`, `DATE`, `DATETIME`, `JSON`. `JSON` — колонка `json`/`jsonb` (или текст с JSON): библиотека разбирает её при чтении, при записи текст JSON собирает метод ресурса; ключом (`PRIMARY`, `FOREIGN`, `unique`) такая колонка быть не может. |
| `constraint` | нет          | `PRIMARY` — первичный ключ таблицы; `FOREIGN` — внешний ключ на другую таблицу. |
| `references` | для `FOREIGN` | Класс сущности, на первичный ключ которой ссылается внешний ключ. Только вместе с `FOREIGN`. |
| `unique`     | нет          | Колонка уникальна в таблице (кроме первичного ключа). По умолчанию `false`. |
| `nullable`   | нет          | Может ли значение быть `null`. По умолчанию `false`. |
| `mode`       | нет          | Битовая маска режимов: `READ`, `WRITE`; сочетаются через `\|`. По умолчанию `READ \| WRITE` (то же, что `READ_WRITE`). `READ` без `WRITE` — колонку не пишет клиент (её заполняет БД). |

**Вторая запись — массив `COLUMNS`.** Те же описания можно записать константой: `имя колонки => описание`, ключи равны параметрам атрибута. Основная запись — атрибуты; массив остался поддержанным, в проекте им описаны только тестовые фикстуры.

```php
public const string ID = 'id';
public const string TITLE = 'title';

public const array COLUMNS = [
    self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
    self::TITLE => ['column' => 'caption', 'type' => self::STRING, 'nullable' => true],
];
```

- Библиотека читает колонки только через `DataSource::getColumns()`: это карта `имя => массив описания` в обеих записях. Атрибуты констант читаются через Reflection один раз на класс за процесс; источник с непустой `COLUMNS` отдаёт её.
- Записи не смешиваются в одном классе: `COLUMNS` вместе с `#[EntityAttribute]` — ошибка `validate()`; строковая константа без атрибута — тоже. Разные сущности могут быть описаны по-разному. Тесты — `test/Model/EntityAttributeTest.php`.

- **Одна таблица — один класс.** Связь таблиц задаёт `getModel()` ресурса, а не сущность. Сущность может описывать не все колонки таблицы. Исключение — условие сущности: несколько сущностей над одной таблицей, по одной на вид записей.
- **Условие сущности** — метод `getCondition(): ?ScalarExpression`: обязательное условие на строки таблицы. Сущность с ним — не вся таблица, а её строки, которые условию отвечают: одна таблица хранит записи нескольких видов (`user_components.component_id = 70`), мягкое удаление (`deleted_at IS NULL`), «действующая строка» (`valid_to IS NULL`), любое сочетание через `AND`/`OR`. Метод возвращает выражение pg_builder; по умолчанию — `null`, сущность — вся таблица:

  ```php
  #[EntityAttribute(type: self::INT, mode: self::READ)]
  public const string COMPONENT_ID = 'component_id';

  #[\Override]
  public static function getCondition(): ScalarExpression
  {
      return new OperatorExpression(
          '=',
          new ColumnReference(self::COMPONENT_ID),
          new NumericConstant('70'),
      );
  }
  ```

  Клиент на условие не влияет. Библиотека ставит его в свои запросы, в запросы записи — метод ресурса:

  | Где | Кто и что делает |
  |---|---|
  | чтение | библиотека: в `FROM` вместо таблицы — подзапрос `(select * from user_components where component_id = 70) as t1`; условие действует и в `JOIN`, и в теле CTE предка |
  | проверки при записи: оставленный ребёнок, дети владельца, текущий ребёнок заменяемой связи, родитель маршрута, цель ссылки | библиотека: добавляет условие в `WHERE` (в скобках, через `AND` с остальными) — строка той же таблицы вне сущности не найдётся, наверху это 404 |
  | изменение, удаление | метод ресурса: ставит условие в `WHERE` своих `UPDATE` и `DELETE` (выражение — `Сущность::getCondition()`); библиотека этого не делает и не проверяет |
  | вставка | метод ресурса: условие не применяется, колонки условия заполняет он или база |

  Новая строка окажется в сущности, только если условию отвечают значения по умолчанию в базе (`component_id integer default 70`, `deleted_at` без значения) — либо значение кладёт в строку `insert()` ресурса: так сделано в `example/user-profile.php`, где у одной таблицы три вида строк.

  Правила выражения — библиотека их не проверяет, выражению верят, как и всей сущности:
  - колонки — именами колонок таблицы в БД и без алиаса таблицы (`new ColumnReference('component_id')`; если имя колонки сущности другое — `self::getColumn(self::KIND)`): выражение стоит и в подзапросе чтения, и в `WHERE` запросов записи, где алиаса нет;
  - значения — константами (`NumericConstant`, `StringConstant`), не параметрами: значения параметров библиотеке взять неоткуда, а частичный индекс PostgreSQL использует только при литерале;
  - каждый вызов возвращает новое выражение: узел pg_builder принадлежит одному запросу, выражение из статического свойства молча уйдёт из прежнего запроса.

  Мягкое удаление — `new IsExpression(new ColumnReference(self::DELETED_AT), IsPredicate::NULL)` (третий аргумент `true` — `IS NOT NULL`): удалённых строк сущность не видит нигде — их нет в списке, связь 1-1 на неё даёт «действующую строку» (условие стоит в `JOIN`), изменение и удаление удалённой строки — 404 (если метод ресурса ставит условие в свой запрос). Когда удалённые строки нужны клиенту, ресурс ставится над сущностью без условия и объявляет атрибуту фильтр `Operator::IsNull` — выбирает клиент.

  Колонку, уникальную лишь среди строк сущности (`user_profile_id`), можно объявить `PRIMARY` — так описывается таблица с составным первичным ключом (аккаунт, компонент) без суррогатной колонки: одна часть ключа закрыта условием, вторая становится `id` ресурса (`test/EntityCondition/CompositeKeyTest.php`). Создаётся такой ресурс через родителя (его `id` — ключ родителя).

  Тихий отказ: `validate()` про условие ничего не знает. Колонку условия ничто не закрывает от записи — атрибут ресурса над ней объявляется `mode: self::READ` самим описанием, иначе клиент изменит значение и строка выйдет из сущности; связь, опирающаяся на колонку условия, тоже не отвергается. У чужого источника метода нет (SQL для него библиотека не строит).
- **Параметры таблицы** — необязательный атрибут над классом сущности `#[Entity(…)]` (`Model\Entity`); параметры добавляются по мере надобности, сейчас один: `lock` — блокировать ли строки таблицы, когда библиотека читает их перед записью: родителя вложенного маршрута (`FOR KEY SHARE`) и детей владельца при записи списка связи «один ко многим» (`FOR UPDATE`) (`Model\RowLock`: `ForUpdate` по умолчанию, `None` — не блокировать; нужно таблице, на которую у роли нет права `UPDATE`), см. [Запись](#запись-insert-update-delete), «Вложенный маршрут». У чужого источника атрибут не объявляется.
- **Первичный ключ** — одна колонка `PRIMARY`; составных нет. Сущность без первичного ключа — связка (таблица связей «объект — водитель»): её описание верно, но она может быть только присоединённым звеном модели (по колонке с `unique`), не основной таблицей и не целью `references`; как писать её строку, решает метод записи ресурса. Правила модели проверяет `validate()` ресурса, а не сущности. `FOREIGN` ссылается на первичный ключ сущности из `references`, `type` совпадает.
- **Сущности верят.** Сущность — источник истины о таблице; с БД её никто не сверяет. Если таблица разошлась с сущностью (миграция без правки сущности), ошибки не будет: неверный `type` даст неверное приведение значения, колонка, объявленная `PRIMARY`/`unique`, но не уникальная в БД, — размноженные строки модели.
- **Проверки в тестах, не в рантайме.** `DatabaseEntitySource::validate()` (общая часть — в `DataSource`) проверяет только согласованность описания (параметры колонок и их значения, один `PRIMARY`, `references` у `FOREIGN`, `TABLE` — от одной до трёх непустых строк, у каждой строковой константы есть `#[EntityAttribute]`).

### Класс ресурса

PHP-класс, унаследованный от `AbstractResource` (`example/Resource/`). Атрибуты описаны PHP-атрибутами над классом — `#[ResourceAttribute('имя', …)]`, по строке на атрибут; остальное — статические методы: тип — `getType()`, связи — `getRelationships()`, модель данных — `getModel()`. Запись объявляется интерфейсами: ресурс, который можно создавать, изменять или удалять, реализует `Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface` и выполняет операцию своим методом; ресурс без них только читается. Констант имён у ресурса нет: имя атрибута — первый аргумент `#[ResourceAttribute]`, имя связи — ключ `getRelationships()`. Описание статическое: парсер, планировщик и план ссылаются на ресурс по `::class`. Экземпляр нужен только исполнителям — его создаёт контейнер зависимостей приложения вместе с зависимостями конструктора ресурса (см. [Сериализация](#сериализация)).

```php
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL)]
#[ResourceAttribute('currency', column: CertificatesEntity::CURRENCY)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq, Operator::Ne])]
#[ResourceAttribute('created_at', column: CertificatesEntity::CREATED_AT, filter: [Operator::Gte, Operator::Lt])]
final class CertificateResource extends AbstractResource implements SerializeInterface, InsertInterface
{
    public static function getType(): string
    {
        return 'certificate';
    }

    public static function getRelationships(): array
    {
        return [
            // внешний ключ: certificates.provider_id → providers.id
            'provider' => new ManyToOne(
                resource: ProviderResource::class,
                relation: [CertificatesEntity::PROVIDER_ID, ProvidersEntity::ID],
            ),
            'detail' => new OneToOne(
                resource: DetailResource::class,
                relation: [CertificatesEntity::ID, CertificateDetailsEntity::CERTIFICATE_ID],
            ),
            'delivery' => new OneToOne(
                resource: DeliveryResource::class,
                relation: [CertificatesEntity::ID, CertificateDeliveryMetaEntity::CERTIFICATE_ID],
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

    // ручная сериализация ради формата nominal: вызывается на экземпляре ресурса (см. «Сериализация»)
    public function serialize(array $tuple, array $fields): ResourceRecord { … }

    // сертификат можно создавать: строку пишет этот метод — обычно вызовом сервиса приложения (см. «Запись методом ресурса»)
    public function insert(InsertOperation $operation, array $link): array { … }
}
```

Значения `INT`, `STRING`, `PRIMARY`, `READ` и т. д. — константы интерфейса `MetadataInterface`, который реализуют `AbstractResource` и `DataSource` (а с ним `DatabaseEntitySource`).

**Атрибут не повторяет то, что сказано у колонки сущности.** Строки `#[ResourceAttribute]` читает `AbstractResource::getAttributes()` (Reflection, один раз на класс за процесс — карту хранит `getAttributeMap()`) и дополняет из колонки: `type` — тип колонки, если свой не задан; `nullable` — как у колонки, если свой не задан (`nullable: false` запрещает клиенту `null` и там, где в колонке NULL бывает); `PRIMARY` — у первичного ключа модели. В строке остаётся то, чего сущность не знает: имя в API, колонка, `mode`, `required`, `filter`, `sort`.

- Порядок строк — порядок атрибутов. Пишется одной строкой.
- Составной атрибут, атрибут ресурса без модели и атрибут, чьей колонки в модели нет, остаются как записаны (последнее — ошибка, её называет `validate()`).
- PHP-атрибут без имени и повтор имени — `LogicException` при первом чтении описания.
- PHP не наследует атрибуты класса: у наследника ресурса без своих строк `#[ResourceAttribute]` берутся атрибуты ближайшего предка, у которого они есть; свои строки заменяют список предка целиком.

**Вторая запись — свой `getAttributes()`.** Ресурс, чьё описание собирается кодом (например, берёт атрибуты другого ресурса и добавляет свои; в проекте так описана только тестовая фикстура `test/Resource/Fixture/ComputedDetailResource`), переопределяет метод и возвращает массив `имя => new ResourceAttribute(…)`, имя в объекте не задаётся. Тогда описания берутся как записаны: PHP-атрибуты над классом не читаются, из сущности ничего не дополняется, `type` обязателен.

```php
public static function getAttributes(): array
{
    return [
        ...CertificateResource::getAttributes(),
        'buyer_email' => new ResourceAttribute(
            column: CertificateDetailsEntity::BUYER_EMAIL,
            type: self::STRING,
        ),
    ];
}
```

Почему связи, тип и модель — методы, а не PHP-атрибуты: метод — обычный код, а модель и связи — структуры с объектами (`LeftJoin`/`InnerJoin`, `OneToOne`/`OneToMany`); разбор кешируется на класс.

#### Описание в классе ресурса

| Что | Описание |
|---|---|
| `getType()` | JSON:API `type` ресурса: в `type` ресурса и в `fields[<type>]`. |
| `#[ResourceAttribute]` над классом | Атрибуты: по строке на атрибут, первым — имя в API. Читает `getAttributes()`. |
| `Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface` | Запись: интерфейс операции — и разрешение клиенту, и способ (метод `insert()`, `update()`, `delete()` ресурса пишет в базу сам). Без интерфейсов ресурс только читается. |

Констант имён у ресурса нет: имя записано один раз, код обращается к нему строкой (`'code'`, `'domains'`). Имена `type` и `id` заняты JSON:API, поэтому атрибута `type` нет.

#### Описание атрибута: `#[ResourceAttribute(...)]`

Параметры `Resource\ResourceAttribute`: первым — имя атрибута в API (в своём `getAttributes()` не задаётся — там имя ключ), остальные именованные:

| Параметр | Обязательный | Описание |
|---|---|---|
| `column` | нет | Колонка ресурса — колонка одной из сущностей `getModel()`, обычно её константа. По умолчанию — имя атрибута. Список колонок (`column: [A, B]`) — составной атрибут; чтобы его читать, ресурс реализует `SerializeInterface`; записывает его, как любой атрибут, метод ресурса: читает значение (`AttributeValues::getArray()`) и раскладывает по колонкам сам. |
| `type` | нет | `INT`, `FLOAT`, `STRING`, `BOOL`, `DATE`, `DATETIME`, `JSON`: тип значения фильтра и сериализации. `JSON` — атрибут-объект над одной колонкой (см. «Атрибут типа `json`» ниже); по нему не фильтруют и не сортируют. По умолчанию — тип колонки; задаётся, когда отличается (и всегда — в своём `getAttributes()`, если атрибут не составной). |
| `constraint` | нет | `PRIMARY` — первичный ключ; у атрибута над первичным ключом модели подставляется сам. Внешний ключ — не атрибут, а связь. |
| `nullable` | нет | Может ли клиент прислать `null`. По умолчанию — как у колонки (в своём `getAttributes()` — `false`). |
| `mode` | нет | Битовая маска `READ`, `WRITE` и `OPTIONAL`; по умолчанию `READ \| WRITE`. `OPTIONAL` — атрибут «только по запросу»: клиент получает его, если назвал в `fields`, а без `fields` атрибута нет ни в ответе, ни в SQL-запросе (первичный ключ `OPTIONAL` быть не может; у колонки сущности бит не объявляется). `READ` без `WRITE` — клиент атрибут не пишет (400). `WRITE` без `READ` — атрибут «только запись» (пароль, PIN): клиент присылает его в документе записи, но не получает — его нет в ответе и в SQL чтения, в `fields` его назвать нельзя (400), `filter`, `sort`, `OPTIONAL` и `PRIMARY` ему не объявляются; значение библиотека не преобразует (хеширование — дело метода записи ресурса). |
| `required` | нет | Когда клиент обязан прислать атрибут: битовая маска `INSERT` (у каждого нового ресурса) и `UPDATE` (в каждом изменении), константы `AbstractResource::INSERT` и `UPDATE` — назвать можно только операцию, интерфейс которой ресурс реализует; без параметра атрибут необязательный. Требуется присутствие в документе; у нового ресурса (`INSERT`) — значение, не `null`, даже при `nullable`; в изменении `null` разрешает `nullable`. Нужен `WRITE`, не для `PRIMARY`. Нарушение — 400 при разборе. |
| `filter` | нет | Операторы фильтра: список `Operator`. Без него атрибут не фильтруется ни в одном endpoint'е. |
| `sort` | нет | `true` — по атрибуту можно сортировать. |
| `class` | нет | Класс значения атрибута — код приложения с правилом в конструкторе или перечисление со значениями. При записи парсер строит объект из присланного значения, см. [Класс значения](#класс-значения). У составного атрибута — один класс на все его колонки. Только у атрибута с `WRITE`. |

- **Имя и колонка разделены:** наружу отдаётся имя, колонку можно переименовать, не сломав клиентов.
- **`type` и `id` зарезервированы JSON:API.** `id` — только имя атрибута `PRIMARY`; колонка `type` выводится под другим именем.
- **Первичный ключ** — ровно один атрибут с одной колонкой; его значение уходит в `id` строкой и в `attributes` не попадает. Идентификатор `detail` и `delivery` — их первичный ключ `certificate_id`.
- **Фильтры и сортировка — в ресурсе** и включаются явно: фильтр без индекса — seq scan, а индексы — свойство таблиц, а не endpoint'а.

#### Связи (`getRelationships()`)

Метод возвращает массив `имя связи → связь`. Имя — строковый ключ массива, у самой связи его нет.

| Аргумент | Описание |
|---|---|
| `resource` | Класс ресурса на другой стороне. |
| `relation` | `[колонка этого ресурса, колонка ресурса resource]`, обе — `INT`. |
| `required` | Необязательный. Когда клиент обязан прислать связь непустой: маска `AbstractResource::INSERT` и `AbstractResource::UPDATE`, как у атрибута (`new OneToMany(resource: …, relation: …, required: AbstractResource::INSERT)`). Непустая — «к одному» не `null`, у «ко многим» остаётся хотя бы один названный ребёнок. Только для связи, которую пишут через ресурс: по внешнему ключу или по владению. |

Связь описывает только отношение ресурсов (вид, ключ и обязательность при записи): фильтра и сортировки у неё нет. Фильтровать и сортировать можно по атрибутам (`filter` и `sort` в `#[ResourceAttribute]`); запрос `filter[provider]=2` по связи отклоняется (400; единственный фильтр по имени связи — наличие связи 1-1, `filter[<связь>][exists]=true`, см. [`filter`](#filter)), хотя в `fields` связь по внешнему ключу называется наравне с атрибутом.

| Связь | `relation` | Вид |
|---|---|---|
| `certificate.provider` | `['provider_id', 'id']` | `ManyToOne`, внешний ключ в строке сертификата |
| `certificate.detail` | `['id', 'certificate_id']` | `OneToOne`, обратная сторона |
| `certificate.delivery` | `['id', 'certificate_id']` | `OneToOne`, обратная сторона |
| `certificate.domains` | `['id', 'certificate_id']` | `OneToMany` |
| `domain.logs` | `['id', 'domain_id']` | `OneToMany` |

- **`OneToOne`** — у строки ресурса не больше одной строки `resource`: колонка `resource` — его первичный ключ или `PRIMARY`/`unique` колонка основной таблицы.
- **`ManyToOne`** — не больше одной строки `resource`, но у неё может быть много владельцев; ключ у владельца: внешний ключ на первичный ключ `resource`. Читается отдельным SQL-запросом (`PreloadReader`).
- **`OneToMany`** — любое число строк; читается отдельным SQL-запросом.
- **Связь по внешнему ключу** (`AbstractResource::getForeignRelationship()`): `ManyToOne` или `OneToOne`, у которых своя колонка — не первичный ключ, а колонка `resource` — его первичный ключ (`certificate.provider`). Пишется из строки самого ресурса, в `fields` перечисляется как атрибут. Через такую связь класса `OneToOne` документ может ещё и изменить саму цель — см. [Изменение цели ссылки](#изменение-цели-ссылки-через-владельца).
- **Только целые ключи.** Ключи связей сравнивает PHP (хеш-таблицы, слияние), а для `int` равенство и порядок в PHP те же, что в PostgreSQL.

Связи описывает ресурс: связь — часть типа ресурса, одинаковая в любом endpoint'е, и любую объявленную связь клиент может подключить через `include`.

#### Модель данных (`getModel()`)

`getModel()` возвращает сущность или бинарное дерево соединений `Model\LeftJoin`/`InnerJoin(left, right, relation)`: из каких таблиц читается ресурс. Крайняя левая таблица — основная; соединения — «к одному». Правая колонка `relation` колонкой модели не считается, поэтому две присоединённые таблицы могут обе иметь `certificate_id`.

Все ресурсы примера читаются из одной таблицы. Ресурс из нескольких таблиц выглядел бы так (детали и доставка — атрибуты сертификата, а не отдельные ресурсы):

```php
public static function getModel(): Join
{
    return new LeftJoin(
        left: new InnerJoin(
            left: CertificatesEntity::class,
            right: CertificateDetailsEntity::class,
            relation: [CertificatesEntity::ID, CertificateDetailsEntity::CERTIFICATE_ID],
        ),
        right: CertificateDeliveryMetaEntity::class,
        relation: [CertificatesEntity::ID, CertificateDeliveryMetaEntity::CERTIFICATE_ID],
    );
}
```

`ModelTree::of($class)->getFrom('cc', $needed)` строит из неё элемент `FROM` узлами pg_builder — `RelationReference` (одна таблица) или `JoinExpression` — только с нужными таблицами: `LEFT JOIN` без нужных колонок отбрасывается, `INNER JOIN` остаётся всегда. `getExpression($column, 'cc')` даёт `ColumnReference` колонки модели. Каждый вызов строит новые узлы, их можно сразу вставлять в запрос. В SQL это выглядит так:

```sql
certificates AS cc JOIN certificate_details AS cc_1 ON cc_1.certificate_id = cc.id
                   LEFT JOIN certificate_delivery_meta AS cc_2 ON cc_2.certificate_id = cc.id
```

Правила дерева (проверяет `ModelTree`, ошибка содержит путь в дереве: `model root.left.right: …`):

- **Основная таблица — крайняя левая.** Она получает алиас места в запросе (`t0`), остальные таблицы — `<алиас>_<номер>` (`t0_1`, `t0_2`) слева направо; номер не зависит от того, какие таблицы подключены.
- **Колонки модели** — колонки всех сущностей дерева, кроме правой колонки `relation` каждого соединения (она равна левой). Остальные имена уникальны: одинаковую колонку двух таблиц сущность переименовывает через `column`.
- **Колонки `relation` ищутся по имени:** левая — в левом поддереве, правая — колонка основной таблицы правого поддерева.
- **Только to-one.** Правая колонка `relation` — `PRIMARY` или `unique`, типы колонок совпадают: строки модели не размножаются.
- **Только нужные таблицы.** `LEFT JOIN` без нужных колонок справа не подключается вместе со всем поддеревом; таблица, через которую присоединяется подключённое соединение, остаётся; `INNER JOIN` подключается всегда.
- **`INNER` значит то, что написано.** `InnerJoin` на верхнем уровне отсекает строки модели без пары; чтобы условие действовало только внутри необязательной части, её берут в скобки — `InnerJoin` справа от `LeftJoin`.

`ModelTree::of($class)` кеширует разбор на класс и бросает `LogicException` при ошибках; `ModelTree::build($class)->getErrors()` — без кеша и исключения (для `AbstractResource::validate()`).

#### Сериализация

Ресурс из строки запроса плана собирает `SerializeReader` по описанию ресурса. Сборщик дерева передаёт ему запись `EntityScanNode::columns` этого ресурса: алиас, карту «колонка модели → колонка строки» (`t1_buyer_email`), `fields` и ключи соединений. Всё, что не зависит от строки, читатель готовит один раз в конструкторе; на каждой строке:

- первичный ключ `NULL` — ресурса в строке нет (`LEFT JOIN`), `null`; иначе он — `id`;
- атрибуты `fields` по порядку: единственная колонка атрибута, приведённая по `type` (`date` — как есть, `datetime` — в формате документа, см. ниже; `NULL` — `null`). Своего формата у отдельного атрибута нет, составной атрибут так не собрать (`LogicException`) — для этого ресурс объявляет `serialize()` (ниже);
- связь по внешнему ключу из `fields` — `{id, type}` цели из своей строки или `data: null`;
- ключи соединений — в служебные `keys` (`NULL` не пишется).

**Колонки сверх `fields`.** Запрос плана выбирает первичный ключ, колонки атрибутов `fields` и ключи соединений; остальное он не выбирает, а ненужный `LEFT JOIN` модели отбрасывает. Ресурс, чьей сериализации нужна колонка, которой нет у запрошенных атрибутов (внутренняя колонка, по которой выбирается вид ресурса), называет её сам — переопределяет `AbstractResource::getRequiredColumns(array $fields): list<string>` (по умолчанию пусто). Метод получает `fields` узла плана и возвращает колонки модели; `EntityScanNodeDraft::withSelect()` добавляет их в список колонок и в карту `EntityScanNode::columns` ресурса. Атрибутом колонка не становится: сам `SerializeReader` её не выводит, в `fields`, фильтрах и сортировке её нет; читает её свой `serialize()` ресурса (ниже). Колонка не из модели — `LogicException` при построении запроса. Пример — `ValidationResource` в `example/polymorphic-document.php`.

**Ресурс — экземпляр из контейнера.** В плане ресурс — имя класса, а исполнителям, которые работают с данными, нужен объект: `ReaderBuilder` берёт его для каждого `SerializeReader` (и `ManualSerializeReader`), `WriterBuilder` — для исполнителей, которые вызывают методы записи ресурса (`ManualInsertResourceWriter`, `ManualUpdateResourceWriter`, `ManualDeleteResourceWriter`, `EntityManualReplaceWriter`), через `container->get(класс ресурса)`. Создаёт объект контейнер приложения вместе с зависимостями конструктора, поэтому `serialize()`, `insert()`, `update()` и `delete()` ресурса — обычные (не статические) методы и могут пользоваться сервисами. Отдельных методов на атрибут (`serialize<Атрибут>()`) нет.

```php
final class ValidationResource extends AbstractResource
{
    public function __construct(
        private readonly UrlGenerator $url_generator,   // зависимость: её подставит контейнер приложения
    ) {}

    public function serialize(array $tuple): ResourceRecord { … }   // $this->url_generator доступен
}
```

- **Из контейнера берутся все ресурсы,** и без зависимостей тоже: ресурса в контейнере нет — исключение контейнера при сборке дерева, до выполнения. В примерах и тестах — `new ArrayContainer(services: ExampleResources::getAll(pdo: $pdo))`.
- **Описание остаётся статическим:** `getType()`, `getAttributes()`, `getRelationships()`, `getModel()`, `getRequiredColumns()` читаются без объекта — парсеру и планировщику контейнер не нужен, план остаётся описанием без состояния.
- **Один объект на все строки и выполнения:** состояние между строками ресурс хранить не должен.
- **Сервис в `serialize()` — не повод ходить в базу или сеть на каждой строке:** это запросы в обход плана (N+1), библиотека их не видит и не запретит.
- **Ручные деревья** создают ресурс сами: `new SerializeReader(source: …, resource: new DomainResource(), columns: QUERY2_DOMAIN)`.

**Ручная сериализация.** Свою обработку данных ресурс объявляет интерфейсом: реализует интерфейс — значит, поддерживает операцию. Для чтения это `Resource\SerializeInterface` с методом `serialize(array $tuple, array $fields): ?ResourceRecord`. По интерфейсу `ReaderBuilder` ставит вместо `SerializeReader` его наследника `ManualSerializeReader`: тот не собирает ресурс по `getAttributes()`, а вызывает метод на каждой строке. Так собирается ресурс, у которого тип или набор атрибутов зависит от строки (полиморфный ресурс — `ValidationResource` в `example/polymorphic-document.php`), и любой свой формат значения: отдельного метода на атрибут (`serialize<Атрибут>()`) больше нет, метод с таким именем никто не вызовет. `CertificateResource` объявляет `serialize()` ради формата `nominal` (`1000.00`).

```php
// ValidationResource: тип и атрибуты выбирает внутренняя колонка method
public static function getRequiredColumns(array $fields): array
{
    return [CertificateValidationsEntity::METHOD];   // не атрибут: без этого запрос плана её не выберет
}

public function serialize(array $tuple, array $fields): ResourceRecord
{
    $method = self::METHODS[$tuple['method']];
    $own = ['status', ...$method['attributes']];     // атрибуты этого метода проверки
    $attributes = [];
    foreach ($fields as $attribute) {                    // только запрошенное, в порядке запроса
        if (\in_array($attribute, $own, true)) {
            $attributes[$attribute] = $tuple[$attribute];
        }
    }

    return new ResourceRecord(id: (int) $tuple['id'], type: $method['type'], attributes: $attributes, relationships: []);
}
```

- **Строка** `$tuple` — «колонка модели → значение» для всех колонок ресурса в запросе: первичный ключ, колонки атрибутов `fields`, колонки `getRequiredColumns()` и ключи соединений. Алиасов запроса (`t0_…`) и колонок других ресурсов той же строки метод не видит; значения — как пришли из базы, без приведения по `type`.
- **`$fields`** — запрошенные атрибуты и связи по внешнему ключу в порядке запроса, один список на все строки. Выводить надо по нему, а не по наличию колонки в `$tuple`: колонка бывает в строке и как ключ соединения или колонка из `getRequiredColumns()`. Метод, который `$fields` игнорирует, отдаст лишние атрибуты или упадёт на невыбранной колонке («Undefined array key»).
- **На методе целиком:** `id`, `type`, атрибуты и связи по внешнему ключу.
- **На узле остаётся:** первичный ключ `NULL` — метод не вызывается, `null`; ключи соединений дописываются в `keys` готового `ResourceRecord` (`setKey()`).
- **Реализовывать интерфейс без нужды нельзя:** с ним в деревьях по плану общая сборка ресурса выключается всегда.
- **Метод без интерфейса никто не вызовет:** `serialize()` у ресурса, который не реализует `SerializeInterface`, — ошибка `AbstractResource::validate()`.
- **Дерево, собранное руками, выбирает узел само:** ошибиться молча нельзя — `SerializeReader` для ресурса с интерфейсом и `ManualSerializeReader` для ресурса без него бросают `LogicException` в конструкторе.

**Атрибут типа `json`.** Колонка сущности `#[EntityAttribute(type: self::JSON, nullable: true)]` и обычная строка атрибута над ней — `#[ResourceAttribute('settings', column: ComponentsEntity::DATA)]` — дают атрибут-объект. Читается он без своего кода ресурса: библиотека разбирает текст колонки (`{"map": "osm"}` → объект, список остаётся списком, пустой объект — объектом, `NULL` — `null`). При записи парсер принимает объект, список или скаляр как есть, а в колонку значение кладёт метод ресурса: `$operation->attributes->getArray('settings')` или `getValue()`, затем `json_encode()`; заменить колонку целиком или слить ключи, решает он. Объявлять составной атрибут для этого не нужно. Ограничения: не JSON в колонке — `JsonException` при чтении строки; пустой объект `{}` из документа, разобранного в массивы, приходит в метод пустым массивом и без его заботы будет записан как `[]`; ключи внутри JSON библиотека не знает — ни фильтра, ни сортировки, ни `fields` по ним.

**Формат даты и времени.** Атрибут типа `datetime` отдаётся в RFC 3339: `2026-12-03T16:56:16+02:00` — текст базы (`2026-12-03 16:56:16.337755+02`) приводится без пересчёта времени: доли секунды отбрасываются, смещение пишется как `±чч:мм`. Атрибут `date` — `2026-12-03`, как отдаёт база. Формат задаёт `ReaderBuilder`: `new ReaderBuilder(pdo: …, container: …, date_time_format: DateTimeFormat::Database)` возвращает прежнее поведение (значение как в базе); по умолчанию — `Document\DateTimeFormat::Rfc3339`. Ограничения: у колонки без часового пояса (`timestamp`, текст SQLite) смещения нет, и библиотека его не выдумывает — выходит `2026-03-29T21:01:47`; значение, которое не разобрать (`infinity`, дата до нашей эры), проходит как есть. Ресурс со своим `serialize()` получает строку базы и формат применяет сам: `DateTimeFormat::Rfc3339->format($value)`.

При записи формат тот же: значение атрибута `date` — `ГГГГ-ММ-ДД`, `datetime` — RFC 3339 со смещением (`Z` или `±чч:мм`, доли секунды допустимы). Сама библиотека его не проверяет: метод записи ресурса берёт значение через `$attributes->getDate('license_end')`, `getDateTime('created_at')` и их `getNullable…()` — получает `DateTimeImmutable` либо отказ 400 с именем атрибута. Метод, который взял строку как есть (`getString()`, `getValue()`), отдаёт проверку базе. Исключение — атрибут с классом значения: его значение парсер приводит по `type` до конструктора.

**Запись методом ресурса.** Зеркало ручной сериализации для записи — интерфейсы `Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface` с методами `insert(InsertOperation $operation, array $link): array`, `update(UpdateOperation $operation, array $link): array`, `delete(DeleteOperation $operation, array $link): array`. Другой записи в библиотеке нет: строку «колонка → значение» она не строит и `INSERT`, `UPDATE`, `DELETE` не выполняет. По интерфейсу `WritePlanner` ставит в ветвь места лист `Manual…ResourceNode`, `WriterBuilder` — исполнителя `Manual…ResourceWriter`, который вызывает метод.

```php
// ресурс с составным атрибутом price = {amount, currency} из колонок nominal и currency: его можно только изменять
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('price', column: [CertificatesEntity::NOMINAL, CertificatesEntity::CURRENCY])]
final class PricedCertificateResource extends AbstractResource implements SerializeInterface, UpdateInterface
{
    public function __construct(
        private readonly CertificateRepository $repository,   // сервис приложения: его подставит контейнер
    ) {}

    public function update(UpdateOperation $operation, array $link): array
    {
        $attributes = $operation->attributes;
        $row = [];
        if ($attributes->has('price')) {                    // в строку — только присланное
            $price = $attributes->getArray('price');        // не объект — InvalidAttributeException, клиенту 400
            $row[CertificatesEntity::NOMINAL] = $price['amount'];
            $row[CertificatesEntity::CURRENCY] = $price['currency'];
        }
        // строку ищут по id И колонкам связи с родителем; не нашлась — пустые ключи, клиенту 404
        $found = $this->repository->update(id: $operation->identity->id, link: $link, row: $row);

        return $found ? [CertificatesEntity::ID => $operation->identity->id] : [];
    }
}
```

- **Интерфейс — и разрешение, и способ:** ресурс с `UpdateInterface` можно изменять, и изменяет его только `update()`; без интерфейса операции парсер отвечает 403. Каждый интерфейс — про свою операцию.
- **Вход** — операция, которую уже проверил парсер: присланные атрибуты (`$operation->attributes` — `Parser\Write\AttributeValues`, имя в API → значение), связи по внешнему ключу (`$operation->references` — `Parser\Write\ReferenceValues`, имя → `PersistentIdentity` или `null`), имя ресурса (`$operation->identity`) и поддерево — операции детей в связях (`getRelationship()`, `hasChildren()`).
- **Чтение значений:** `has(имя)` — прислано ли (хотя бы и `null`); `getString()`, `getInt()`, `getFloat()`, `getBool()`, `getArray()`, `getDate()`, `getDateTime()` и их пары `getNullable…()` проверяют тип и сами бросают `InvalidAttributeException` с именем атрибута; `getValue()` — как прислано; `getObject()` — объект [класса значения](#класс-значения). Типы — как в JSON, без приведения (`getFloat()` принимает и целое). У связей — `getIdentity()` и `getId()`. Спросить неприсланное — `LogicException`: сначала `has()`. Всё присланное разом — `toArray()`.
- **Контекст операции** — `$link`: колонки связи с родителем → значение (у корня без вложенного маршрута пусто). Всё, что относится к запросу или приложению (пользователь, локаль), ресурс получает через конструктор.
- **На методе целиком:** все таблицы модели, присланные атрибуты и ссылки, условие сущности, привязка к родителю по `$link` и ответ — первичный ключ и колонки, по которым привязываются дети (полный список — в разделе [Запись](#запись-insert-update-delete), «Что берёт на себя метод ресурса»). Детей ресурса метод не пишет: их операции библиотека отправит в методы их ресурсов с ключами из ответа.
- **Проверяется** только ответ: в непустых ключах есть первичный ключ ресурса, иначе `LogicException`; пустые ключи у изменения и удаления — 404.
- **Не проверяется:** метод, который не записал присланный атрибут, молча его теряет.
- **Плохое значение от клиента** метод отклоняет исключением `Resource\Exception\InvalidAttributeException(attribute, detail)` (его же бросают методы `AttributeValues`): значения парсер не проверяет. Развилка места (`WriteOperationWriter`) превращает его в `WriteInvalidAttributeException` — 400 с `meta: {type, id | lid, attribute}`.
- **Ограничение базы:** `PDOException` из метода, который значит нарушение внешнего ключа, уникальности, `NOT NULL` или `CHECK`, развилка превращает в `WriteConstraintException` (404, 409, 400). Любое другое исключение метода дойдёт до клиента как 500.
- **Правило над несколькими ресурсами документа проверяет ресурс-владелец в своей записи.** `insert()` и `update()` получают операцию со всем поддеревом — дети лежат в её связях — и выполняются раньше записи детей. Метод смотрит на состав документа (`$operation->hasChildren(name: 'vehicle')`, `getRelationship()`) и отказывает исключением `Resource\Exception\InvalidOperationException(detail)`; развилка места превращает его в `WriteInvalidOperationException` — 400 с `meta: {type, id | lid}`, ни один ребёнок ещё не записан. Правило действует на любом адресе, который пишет этот ресурс: повторять его в контроллерах не нужно. **Полиморфный ресурс** — тот, чей вид определяется тем, какая из его частей пришла (объект — машина либо станция; аккаунт — с логином либо временный, со своими правами доступа), — проверяет состав при создании именно так: ровно одна часть вида, недопустимые сочетания частей. Границы: при изменении метод видит документ, а не базу (что уже записано, узнаёт своим запросом); если ресурс вложен в чужой документ, владелец над ним к моменту отказа уже записан — его отменяет откат транзакции.
- **Метод без интерфейса никто не вызовет:** `insert()`, `update()` или `delete()` у ресурса, который не реализует интерфейс операции, — ошибка `AbstractResource::validate()`.

Ручные деревья (`example/document.php`, `DocumentTreeTest`) ставят те же узлы (`ManualSerializeReader` — для сертификата): их SQL написан руками (`QUERY1`–`QUERY4` в `example/db/connection.php`), а где в строке лежат колонки ресурса, говорят записи колонок там же (`QUERY1_CERTIFICATE`, `QUERY2_DOMAIN`, …) — то, что по плану даёт `EntityScanNode::columns`.

#### Класс значения

Правило значения записывается один раз — в конструкторе класса приложения, а атрибут ресурса называет этот класс. Это правило входа от клиента, а не свойство таблицы, поэтому у колонки сущности параметра `class` нет:

```php
#[ResourceAttribute('vin', column: VehiclesEntity::VIN, class: VinAttribute::class)]
#[ResourceAttribute('distance_unit', column: VehiclesEntity::DISTANCE_UNIT, class: DistanceUnit::class)]   // enum DistanceUnit: string
#[ResourceAttribute('location', column: [VehiclesEntity::LATITUDE, VehiclesEntity::LONGITUDE], nullable: true, class: LocationAttribute::class)]
final class VehicleResource extends AbstractResource
```

При записи парсер документа строит из присланного значения объект (`Resource\AttributeObjectBuilder`) и кладёт его в `AttributeValues` операции:

```php
// в insert()/update() ресурса
$vin = $operation->attributes->getObject('vin');                 // VinAttribute
$location = $operation->attributes->getNullableObject('location');   // LocationAttribute или null
$written = $this->repository->update($id, ...$operation->attributes->getObjects());
```

- **Перечисление** (со значениями) — `tryFrom()`; неизвестное значение — 400.
- **Класс над одной колонкой** — значение идёт единственным аргументом конструктора.
- **Класс над несколькими колонками** (составной атрибут) — значение обязано быть объектом, его члены идут в конструктор по именам параметров: `{"longitude": 24.1, "latitude": 56.95}` → `new LocationAttribute(latitude: 56.95, longitude: 24.1)`. Лишний член и нехватка обязательного — 400, так что «широту без долготы» прислать нельзя. n-й параметр конструктора соответствует n-й колонке атрибута: по ней берётся тип.
- **Тип** проверяется до конструктора: у обычного атрибута — по его `type` (не задан — он взят у колонки), у составного — по `type` колонки каждого члена; как в JSON, без приведения (целое для `float` допустимо); `date` и `datetime` приходят в конструктор уже `DateTimeImmutable`.
- **Отказ** — любое исключение (`\Exception`) из конструктора: его текст уходит клиенту как `detail`, статус 400, указатель — на атрибут (`/data/attributes/vin`). Отказ происходит при разборе, до первого запроса в базу. Ошибка PHP (`\Error`) — расхождение описания, `LogicException`.
- **`null`** — объекта нет: стирание видно по `getNullNames()` (имена атрибутов, присланных `null`), пустого состояния у класса нет.

Что из объекта попадёт в колонку, решает метод записи ресурса: в базу пишет только он. Метод, который пишет присланное значение (`getValue()`), а не объект, проверку классом всё равно получает — её делает парсер, — но преобразование конструктора (обрезанные пробелы) в базу не попадёт. При чтении классы не применяются. `validate()` ресурса сверяет класс с атрибутом: класс существует, атрибут записываемый (у атрибута без `WRITE` объект не строится — `class` там ошибка), число параметров конструктора равно числу колонок, тип параметра принимает значение своего типа, перечисление — со значениями и над одной колонкой. Класс действует только в том ресурсе, где назван: два ресурса над одной колонкой называют его каждый сам, и ресурс, забывший `class`, получает значение без проверки. Тесты — `test/ValueClass/ValueClassTest.php`.

#### Проверки

Константы не проверяются в рантайме. Их проверяет `AbstractResource::validate()` в тестах:

- `getType()` не пустой; у атрибутов только известные ключи и допустимые значения; `column` и `columns` не вместе; `type` есть, если нет `columns`;
- нет атрибута `type`, `id` — только `PRIMARY`;
- ровно один несоставной `PRIMARY`, нет `FOREIGN` у атрибута;
- связи: имена уникальны и не совпадают с атрибутами, `resource` — наследник `AbstractResource`, обе колонки `relation` есть в моделях и имеют тип `INT`, у `OneToOne` колонка цели уникальна;
- `filter`/`sort` — правильной формы и не у составных атрибутов;
- `mode` атрибута — маска `READ`, `WRITE`, `OPTIONAL`; нужен хотя бы один из `READ` и `WRITE`; атрибут без `READ` («только запись») — не `PRIMARY`, не `OPTIONAL`, без `filter` и `sort`; первичный ключ не `OPTIONAL`;
- ресурс с читаемым составным атрибутом реализует `SerializeInterface` (составному атрибуту «только запись» он не нужен); метод `serialize()`, `insert()`, `update()` или `delete()` без своего интерфейса — ошибка: его никто не вызовет;
- `required` атрибута и связи называет только операции, интерфейс которых ресурс реализует (`InsertInterface` для `INSERT`, `UpdateInterface` для `UPDATE`);
- что делает сам метод записи, `validate()` не видит: таблицы модели, условие сущности и принадлежность родителю — на совести метода (см. [Запись](#запись-insert-update-delete)). Когда части объекта связаны правилами и создавать их по одной нельзя, правило проверяет `insert()` владельца; корень, который создаёт весь агрегат одним UseCase, — прототип `example/aggregate-usecase.php` (планировщик не умеет не спускаться к детям такого корня);
- модель: правила `ModelTree`, все колонки атрибутов есть в модели, первичный ключ уникален в основной таблице.

## Схема адреса: пути и значения

Задача: адрес может быть составным (`/certificates/1/domains/2`, `/sensors/5/calibrations/50/points`), и библиотеке нужно знать, какой ресурс запрашивают, под какими предками он должен лежать, какие значения пришли в адресе — и какие связи ресурса на этом адресе вообще доступны. Решение одно для чтения и записи — схема адреса `Schema\Schema`: один объект получают парсер и планировщик. Слоя `Route` (`RoutePath`, `RouteSegment`) больше нет.

### Схема

Схема — дерево из одного класса: ресурс узла, разрешённые пути от него и, если он назван в адресе, его id. Схему строит приложение (контроллер) на каждый запрос.

```php
// PATCH /certificates/1/domains/2; документ может нести журнал домена
$schema = new Schema(
    resource: CertificateResource::class,
    relationships: [
        'domains' => new Schema(
            resource: DomainResource::class,
            relationships: [
                'logs' => new Schema(
                    resource: LogResource::class,
                ),
            ],
            id: Schema::getCanonicalId(resource: DomainResource::class, id: $domain_id),
        ),
    ],
    id: Schema::getCanonicalId(resource: CertificateResource::class, id: $certificate_id),
);
```

- **Имя пути — имя связи ресурса.** Ключ в `relationships` — связь из `getRelationships()` ресурса узла; её описание (вид, колонки, `required`) берётся оттуда, схема его не повторяет. Ресурс узла ниже обязан совпасть с целью этой связи — так по дереву видно, какой ресурс стоит за каждым путём, а расхождение — ошибка схемы.
- **Связи, не названной в схеме, на адресе нет**, хотя ресурс её и объявляет: в документе записи её нельзя прислать (400), и её `required` не действует; в `include` её нельзя назвать (400, см. «Чтение»).
- **Поддерево — самостоятельная схема**: его можно собрать один раз и вставить в схемы разных адресов.
- **id — целое.** Строку из адреса превращает в него `Schema::getCanonicalId(resource, id)`: запись, которая не может быть id (`" 1"`, `"01"`, `"1.0"`, `"1 OR 1=1"`, число длиннее 64 бит), — `ResourceNotFoundException` (404).
- **Ошибка в схеме — `LogicException`**, а не ошибка клиента: связь не объявлена, узел другого ресурса, нарушены правила адреса.

### Адрес

Узлы с `id` от корня схемы вниз — цепочка адреса, от дальнего предка к запрошенному ресурсу. Какой узел запрошен, говорит тот, кто схему читает:

| Кто | Запрошенный узел | Метод `Schema` |
|---|---|---|
| `UpdateDocumentParser`, `DeleteDocumentParser` (`PATCH`, `DELETE`) | ПОСЛЕДНИЙ узел с `id` | `getResourceNode()` |
| `InsertDocumentParser` (`POST`) | первый узел БЕЗ `id` | `getCollectionNode()` |
| `WritePlanner` | тот же, что у парсера: по операциям запроса | оба |
| `SelectPlanner`, `QuerySchemaChecker` (`GET`) | узел адреса, чей ресурс запрошен; есть у него `id` — один ресурс, нет — коллекция | `getNode(resource)` |

- **Одна схема — два адреса.** «Сертификат 1 → `domains`» — это и сертификат 1 с его доменами (`PATCH /certificates/1`, `GET /certificates/1?include=domains`), и домены сертификата 1 (`POST /certificates/1/domains`, `GET /certificates/1/domains`). Различает их операция, а при чтении — запрошенный ресурс.
- **Забытый id — ошибка, а не список вместо объекта**: у схемы изменения корень обязан иметь `id`, схема создания обязана кончаться узлом без `id` (`LogicException`).
- **У предка есть `id` и ровно одна связь** — следующий шаг адреса, и это связь по владению от родителя к ребёнку (первичный ключ на стороне предка). Ребёнок о родителе ничего не объявляет. Чужой источник на любой из сторон — ошибка.
- **Через адрес передаются только первичные ключи** — только чтобы задать путь. Колонку ключа библиотека берёт из описания ресурса; других условий у узла нет.
- **Узел с `id` ниже запрошенного** (только при создании) — цель связи-ссылки, которую назначает приложение: `POST /employees/7/accounts` — схема аккаунта со связью `employee` и `id: 7`. Клиент эту связь не присылает (400), в операции она лежит в `references`. При изменении и удалении узел с `id` — всегда шаг адреса.
- **Все правила адреса — в `Schema`** (`getResourceNode()`, `getCollectionNode()`, `getNode()`, `getLinks(node)` — предки со связями, от ближайшего). Парсеры и планировщики чтения и записи получают один объект и берут из него каждый своё.

### Куда попадает каждое значение

| Значение | Чтение | Запись |
|---|---|---|
| запрошенный ресурс | корень дерева запроса: `parse(resource: DomainResource::class, …)` — по нему планировщик находит узел схемы | парсер: `parse(document, schema)`, `parse(schema)` |
| его id | условие в запросе корня, узел `ThrowIfNotFoundNode` | id операции (`UpdateOperation`, `DeleteOperation`) |
| предки и их id | предки корневой строки — CTE запросов | узел `EntityRouteParentNode` — проверка родителя и колонка связи |
| пути запрошенного узла | связи, которые можно подключить (`include`), отобрать по наличию и получить ссылкой | связи, которые может нести документ |

Значения лежат в плане, как значения фильтров: план строится на адрес. Параметр `arguments` у `ReaderBuilder::execute()` к адресу отношения не имеет — это произвольный массив, который как есть получают чужие источники при чтении; у записи такого параметра нет.

### Чтение

```php
// Запрошенный ресурс называет вызывающий: по нему в схеме находится запрошенный узел
new QuerySchemaChecker()->check(query_request: $query_request, resource: DomainResource::class, schema: $schema);   // include
$tree = new QueryParser()->parse(resource: DomainResource::class, query_request: $query_request);
$plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
$document = $builder->execute(plan: $plan);
```

Из ресурса схема берёт только описание названной связи; куда идти дальше, решают её узлы. Глубже описанного чтение не уходит, хотя ресурс и объявляет связи дальше:

- **`include`** — каждый путь идёт по узлам схемы от запрошенного вниз. Схема называет `domains` — `include=domains.logs` недоступен, пока под `domains` не назван `logs`.
- **`filter[путь][exists]`** — путь связи идёт по тем же узлам.
- **Связь-ссылка по внешнему ключу** (`certificate.provider`) ведёт себя как поле: `QueryParser` кладёт её в поля ресурса по умолчанию. Если схема её не называет, на этом адресе её нет: в `relationships` ресурса она не выводится, идентификатор цели клиент не получает, а явный `fields[certificate]=provider` — ошибка.

Клиенту на выход за схему отвечает `QuerySchemaChecker` — отдельный шаг до `QueryParser` (парсер берёт связи из ресурса и о схеме не знает): `InvalidQueryException` (400) с именем параметра. Если шаг пропущен, планировщик глубже схемы всё равно не уйдёт: неназванную ссылку он уберёт из полей сам, а на лишний `include` ответит `LogicException` — ошибкой программы, а не 400. Атрибуты, обычные фильтры и сортировку схема не ограничивает.

Запрос строки каждого предка по id становится дальним предком корневой строки — тем же механизмом, что [цепочка предков](#цепочка-предков):

```sql
with p2 as (select id from assets where id = :…),
     p1 as (select id from asset_tags where id = :… and asset_id in (select id from p2))
select … from tag_notes where asset_tag_id in (select id from p1)
```

Условие доходит и до запросов подключённых ресурсов. Атрибут родителя у ребёнка (`asset_id`) не нужен, прислать такой фильтр в обход адреса клиент не может. Условия самих предков (условия их сущностей, view, RLS) применяются целиком.

| Адрес | Узел плана → читатель | Результат пуст | Доп. запросов |
|---|---|---|---|
| ресурса | `ThrowIfNotFoundNode` → `ThrowIfNotFoundReader` | 404 | 0 |
| коллекции под предками, строки есть | `EntityThrowIfRouteNotFoundNode` → `EntityThrowIfRouteNotFoundReader` | — | 0 |
| коллекции под предками, пусто, цепочка есть | то же | 200, `data: []` | 1 |
| коллекции под предками, пусто, цепочки нет | то же | 404 | 1 |
| коллекции без предков или адреса нет | нет | 200, `data: []` | 0 |

- **Адрес ресурса.** Корневому ресурсу добавляется условие `<первичный ключ> = id`; объявлять у ресурса фильтр по `id` не нужно. Условие «под этими предками» стоит в самом запросе, поэтому пустой результат и значит «по этому адресу ничего нет»: `ThrowIfNotFoundReader` своего запроса не имеет, он бросает `Executor\Exception\SelectNotFoundException` (404) на пустом потоке. В документе `data` — объект.
- **Адрес коллекции под предками.** Пустой список законен (у родителя может не быть детей), поэтому «нет детей» от «нет родителя» отличает запрос цепочки — строка ближайшего предка со всеми его предками. `EntityThrowIfRouteNotFoundReader` выполняет его, только если не прочитано ни одного ресурса: строка есть — пустой список, нет — 404.

### Запись

```php
// PATCH /certificates/1/domains/2
$statement = new UpdateDocumentParser()->parse(document: $document, schema: $schema);
$plan = new WritePlanner()->plan(resource: DomainResource::class, statements: [$statement], schema: $schema);
$writer = $writer_builder->getRoot(plan: $plan, statements: [$statement]);
```

- **Парсер берёт ресурс и id из запрошенного узла схемы.** Отдельных `resource` и `id` у парсеров нет, поэтому id операции и id адреса разойтись не могут. `data.type` и `data.id` документа обязаны совпасть с адресом (409). `InsertDocumentParser` берёт первый узел без `id`, `UpdateDocumentParser` и `DeleteDocumentParser` — последний узел с `id`; такого узла в схеме нет — `LogicException`.
- **Документ несёт только связи, названные в узле схемы** — на любую глубину: ресурс из `included` разбирается по узлу схемы своей связи. Связь не названа — 400 `relationship … is not in the schema of this address`; связи нет у ресурса вовсе — прежний 400 `unknown relationship`.
- **Планировщик берёт из адреса только предков.** Родитель даёт корню колонку связи — метод ресурса получает её в `$link`: при вставке он пишет её в строку, при изменении и удалении ищет строку по id и по ней — ресурс чужого родителя по этому адресу не находится (404 ресурса).
- **Родитель проверяется до первой записи**, одним запросом на весь адрес (`EntityRouteParentWriter`, `FOR KEY SHARE` на строке родителя): предок родителя — вложенным условием `… AND sensor_id IN (SELECT id FROM sensors WHERE id = :id_1)`. Нет — 404 с именем родителя. Здесь запись отличается от чтения, где проверка выполняется только при пустом результате: вставке нужна заблокированная строка родителя. Подробнее — [Запись](#запись-insert-update-delete).

В примерах и тестах, которым не важно, что именно адрес разрешает, схему «всё, что объявил ресурс» строит `Example\Schema\DeclaredSchema` (`of()`, `ofAddress()`, `ofPath()`). В библиотеке такой схемы нет намеренно.

### Что рассматривали и отвергли

- **`parent`, `relationship`, `parent_id`/`route_id` отдельными параметрами** — первый вариант: один родитель, значения в разных вызовах, разный вид у чтения и записи.
- **Путь массивом «ресурс → имя аргумента», значения у сборщика.** План не зависел от адреса, но для этого понадобились метки на месте значений и подстановка при сборке; опечатка в имени обнаруживалась только при выполнении.
- **Отдельный путь маршрута (`RoutePath`) рядом со схемой.** Работал до появления схемы: звенья с id, связь между соседями путь искал сам. Со схемой адрес описывался бы дважды; схема его заменила, связь между соседями теперь названа явно.
- **Описание связи целиком в схеме** (вид, колонки) — повторяло бы `getRelationships()`; **классы на каждую форму связи** (ссылка, новый ресурс, идентификатор) — несли один бит, известный из документа; **плоский список путей через точку** — дерево нагляднее; **связи ресурса ниже корня без названия в схеме** — возвращали бы правила ресурса, написанные для другого адреса.
- **Пометка узла `data` в схеме и связь от ребёнка к родителю ради адреса** — не понадобились: запрошенный узел выбирает операция, а при чтении — запрошенный ресурс.
- **Отдельный объект адреса с двумя фабриками (`SchemaAddress::ofResource()` / `ofCollection()`)** между схемой и парсером — лишний шаг в коде контроллера: парсер и так знает свою операцию.
- **Ключи — константы колонок сущностей** (`CertificatesEntity::ID => 1`). Первичный ключ у разных сущностей — одна и та же строка `'id'`, в одном массиве значения затирают друг друга.
- **Произвольные условия по колонкам в узле.** Адрес превращался в серверный фильтр и во второй способ писать в колонки; решено передавать только первичные ключи.
- **Проверка родителя отдельным запросом до чтения.** Лишний запрос при каждом чтении; условие предка и так стоит в основном запросе.

### Ограничения

- Звено, которое не сошлось, не называется: ошибка ресурса называет сам ресурс, ошибка коллекции и ошибка записи — ближайшего предка.
- Вложенный адрес к связи «к одному» (`/assets/1/vehicle`) при чтении и предок над чужим источником не поддержаны.
- При изменении нельзя назначить цель ссылки из адреса: там узел с `id` — всегда шаг адреса.
- Ресурс, вложенный сам в себя (`/nodes/1/nodes`), при чтении читается как адрес ресурса: узел по запрошенному ресурсу тогда не различить.
- Форму связи в документе (существующий ресурс или новый) по-прежнему определяет вид связи и то, новый ли ресурс: ссылка `OneToOne` нового ресурса принимает и новую цель (`lid`), остальные ссылки — только существующую. Адрес не может запретить одну из форм.
- Исключение 404 при чтении бросается при `json_encode()` документа, а не при `execute()`.
- Ресурс назван дважды у чтения (дерево запроса и адрес) и у `WritePlanner::plan()` (параметр `resource` и адрес); планировщики проверяют, что они совпадают.

Тесты — `test/Schema/`, `test/Route/`. Примеры — `php example/schema-select.php`, `php example/route-select.php` и пять сценариев с деревом читателей, написанным руками, в `example/route-select/`.

## Открытые вопросы

- **Схема адреса.** Есть (см. [Схема адреса: пути и значения](#схема-адреса-пути-и-значения)): пути и идентификаторы адреса. Не решено: ограничение атрибутов в `fields`, фильтров по атрибутам и сортировки по адресу; адрес не может разрешить новую цель у ссылки или запретить одну из форм связи.
- **Цепочка предков: `LEFT JOIN` в теле CTE.** Цепочка реализована (см. [Цепочка предков](#цепочка-предков)); тело CTE переносит FROM строки как есть. Не решено, отбрасывать ли `LEFT JOIN` 1-1 ресурсов без фильтров.
- **Фильтры.** Длина списка оператора `in` не ограничена (каждое значение — параметр запроса; у PostgreSQL предел — 65535 параметров на запрос).
- **Параметры маршрута.** Строку адреса никто не разбирает: схему (`Schema`) со значениями (целыми) строит вызывающий, её получают парсеры и планировщики. Шаг адреса — только связь по владению между сущностями; вложенный адрес к связи «к одному» (`/assets/1/vehicle`) и предок над чужим источником не поддержаны. Чужим источникам аргументы маршрута передаются как есть при чтении — аргументами `ReaderBuilder::execute()`.
- **Режимы атрибута.** «Только запись» (`mode: self::WRITE`, пароль) поддержан. «Только при вставке» (логин) маска позволила бы записать новым битом, но поддержки нет.
- **Согласованность чтения.** Запросы родителя и ребёнка видят базу в разные моменты; при параллельной записи документ может оказаться несогласованным (ребёнок без родителя пропускается, а не ломает ответ). Чтение в одной транзакции `REPEATABLE READ` — забота вызывающего.
- **Чужие источники.** Детей над чужим источником нельзя записать через владельца, который уже есть в базе (список связи — её полный состав, а детей владельца находит SQL); нет связи 1-1 у ресурса внутри общей строки и транзакции: откат базы не вернёт то, что метод ресурса записал в источник.
- **Merge по неквалифицированным колонкам.** `HashToMergeRule` хранит порядок владельца колонкой без ресурса: одинаковый ключ разных таблиц не отличить.
- **Обратная сторона связи.** `certificate.domains` и `domain.certificate` — стороны одного внешнего ключа; выводить одну из другой или из `FOREIGN` сущностей?
- **Тип и `nullable` атрибута из сущности.** Атрибут повторяет `type` и `nullable` колонки; выводить или проверять совпадение в `validate()`?
- **Запись: порядок соседних связей.** Сейчас — порядок объявления в `getRelationships()`. Ссылка `certificate_delivery_meta` → `certificate_details` в сущностях не описана (колонка-первичный ключ не несёт `references`), поэтому не проверяется: разрешить `references` у `PRIMARY` и сортировать соседей топологически? Та же ссылка делает `delivery` без `detail` невставляемым, а отказывает только база.
- **Запись: ответ и точка входа.** Формат ответа решён (`201` + `Location` + `{statements: {type, id}}` у `POST`, `204` у `PATCH` и `DELETE`, без перечитывания), но контроллера и транзакции нет.
- **Запись: число запросов.** `StatementRunner` (запросы-проверки библиотеки) готовит запрос на каждый вызов, кеша подготовленных запросов нет. На каждого изменяемого, нового и удаляемого ребёнка — отдельный вызов метода ресурса, то есть не меньше запроса на ребёнка; пакетной записи детей одной связи нет.
- **Запись: многие-ко-многим.** Не поддерживается: связь через таблицу связки убрана до необходимости.
- **Запись: ресурс с двумя родителями.** Ссылка по `lid` на ресурс из другой ветки дерева запрещена (400).
- **Запись: параметры маршрута.** `POST /certificates/1/domains` работает через `EntityRouteParentNode` плана (родитель проверяется, нет — 404); разбор маршрута не сделан. Цели связей по внешнему ключу до запроса не проверяются: несуществующая — `WriteConstraintException` (404) при выполнении.
- **Запись: ошибки базы, типы значений, конкурентный доступ.** Нарушение ограничения базы запросом метода ресурса (`PDOException`) — `WriteConstraintException` (внешний ключ: 404 — цели нет, 409 — на удаляемое ссылаются; уникальность — 409; `NOT NULL` и `CHECK` — 400), какой атрибут или связь виноваты, ошибка не называет (имя ограничения базы — в `$name`); остальные ошибки базы (тип или длина значения) — исключение PDO как есть; значения атрибутов парсер не проверяет (тип, формат `date` и `datetime` проверяют методы `AttributeValues`, которыми метод ресурса читает значения); обязательность (`required`) проверяется только по форме документа — что объект остаётся полным после создания (последний ребёнок удалён через `PATCH` или `DELETE`), не гарантируется; версий строк (ETag) нет.
- **Запись: `PUT` и `PATCH`.** Сейчас только `PATCH`, где список to-many — всегда полный состав связи; строго частичный `PATCH` и `PUT` как полная перезапись обсуждались и отложены.
- **Запись: частичное изменение списка.** Пометки операции у элементов (`meta.op`) убраны: изменить состав связи, не перечисляя всех детей, сейчас нельзя. Пометки могут вернуться, когда появится задача с большими списками.
- **Запись: что должен метод ресурса.** Условие сущности, принадлежность родителю (`$link`) и все таблицы модели — на методе записи, и библиотека их не проверяет: забытое условие или колонка связи в `WHERE` — тихая ошибка. Готовых средств для этого в библиотеке нет (помощник `Example\Database\MainTableWriter` — только для примеров и тестов).
- **Запись: связь «к одному» по владению** выполняется парой `WriteJoinNode` + `EntityManualReplaceNode`, а не узлами связи «один ко многим»: изменение ребёнка обходится без отдельного чтения, его принадлежность проверяет `update()` ресурса по `$link`.
- **Обратные связи без `include`.** Связь, у которой ключ на другой стороне (`certificate.domains`), без `include` не известна: не отдавать её или отдавать без `data`?

## Использование

Точки входа в самой библиотеке пока нет: стадии соединяет вызывающий код, как контроллер примера (`example/Controller/CertificatesController`):

```php
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;

try {
    // $query_request — объект QueryRequest, собранный из параметров запроса
    $tree = (new QueryParser())->parse(resource: CertificateResource::class, query_request: $query_request);   // 1
    $plan = (new SelectPlanner())->plan(tree: $tree)['sql'];              // 2–3: план с SQL; можно кешировать
    // 4: новое дерево читателей и реестр; $container — PSR-11 контейнер приложения
    $document = (new ReaderBuilder(pdo: $pdo, container: $container))->execute(plan: $plan);

    $body = json_encode($document);                                     // 5–6: запросы выполняются здесь
} catch (JsonApiExceptionInterface $e) {
    // отказ клиенту: $e->getStatus() — 400 (запрос) или 404 (ресурса из адреса нет — уже при json_encode()),
    // $e->getReason() — машинный код причины, тело — ['errors' => [$e->toError()]]
}
```

**Отказы клиенту — один интерфейс.** Каждое исключение библиотеки, которое значит «запрос плохой», реализует `JsonApiExceptionInterface`: `getStatus()` (400, 403, 404, 409), `getReason()` (enum `ErrorReason` — машинный код причины), `getPointer()` (место отказа, если известно: параметр запроса, JSON Pointer в документе, имя атрибута) и `toError()` (объект ошибки JSON:API). Приложению хватает одной ветки `catch`; подробности — в свойствах классов.

| Исключение | Когда | Статус | `getReason()` |
|---|---|---|---|
| `Parser\Exception\InvalidQueryException` | разбор запроса | 400 | `InvalidQuery` |
| `Parser\Exception\InvalidDocumentException` | разбор документа записи | 400 / 403 / 409 | `InvalidDocument` / `Forbidden` / `Conflict` |
| `Parser\Exception\ResourceNotFoundException` | разбор: id из адреса не число | 404 | `NotFound` |
| `Executor\Exception\SelectNotFoundException` | чтение: нет ресурса или родителя из адреса | 404 | `NotFound` |
| `Executor\Exception\WriteNotFoundException` | запись: нет ресурса, чужой ребёнок, нет родителя | 404 | `NotFound` |
| `Executor\Exception\WriteForbiddenException` | запись: список связи «один ко многим» не называет ребёнка владельца, а удалять детей этого ресурса нельзя | 403 | `Forbidden` |
| `Executor\Exception\WriteInvalidAttributeException` | запись: значение атрибута не принято | 400 | `InvalidAttribute` |
| `Executor\Exception\WriteInvalidOperationException` | запись: операцию отклонило правило ресурса (`insert()`, `update()`, `delete()` бросил `InvalidOperationException`) | 400 | `InvalidDocument` |
| `Executor\Exception\WriteConstraintException` | запись: запрос метода ресурса нарушил ограничение базы | 404 / 409 / 400 | `RelatedNotFound`, `StillReferenced`, `NotUnique`, `MissingValue`, `CheckFailed` |

Всё остальное (`LogicException`, исключения PDO, исключение контейнера) отказом клиенту не является — это 500. У `WriteConstraintException` вид ограничения — в `$constraint` (`FOREIGN_KEY`, `UNIQUE`, `NOT_NULL`, `CHECK`), а имя ограничения, как его назвала база (у `NOT NULL` — колонка), — в `$name`: по нему приложение может дать свой текст; клиенту (`toError()`) оно не отдаётся, а при сообщениях базы не на английском остаётся `null`.

Отладка: `SelectPlanPrinter::getTree($plan)` — дерево плана, `SelectPlanPrinter::getQueries($plan)` — SQL и параметры каждого запроса, `ReaderBuilder::build()->explain()` — дерево читателей.

Запись соединяется так же (подробно — [Запись](#запись-insert-update-delete)):

```php
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;

$pdo->beginTransaction();
try {
    $schema = new Schema(
        resource: CertificateResource::class,
        id: Schema::getCanonicalId(resource: CertificateResource::class, id: $id),
    );
    $statement = new UpdateDocumentParser()->parse(document: $body, schema: $schema);   // 1
    $plan = new WritePlanner()->plan(resource: CertificateResource::class, statements: [$statement]);                      // 2
    $writer = new WriterBuilder(pdo: $pdo, lock: true, container: $container)->getRoot(plan: $plan, statements: [$statement]); // 3
    $writer->execute();                                                                                          // 4
    $pdo->commit();                                    // 204 No Content
} catch (JsonApiExceptionInterface $e) {
    $pdo->rollBack();                                  // $e->getStatus(): 400, 403, 404 или 409; тело — ['errors' => [$e->toError()]]
}
```

Отладка записи: `$writer->explain()` — дерево исполнителей. Запросы записи выполняет код приложения — методы ресурсов; свои запросы-проверки библиотека в журнал не пишет (`error_log()` в коде библиотеки нет — он остался только в примерах и прототипах). Чтобы увидеть SQL, запросы журналирует сама база или обёртка над `PDO` на стороне приложения. `php example/patch-document.php` печатает дерево операций, план и дерево исполнителей текстом.

## Разработка

```bash
composer install
vendor/bin/phpunit --testsuite unit                # модульные тесты, в том числе test/Model
vendor/bin/psalm                                   # статический анализ
php example/document.php                           # документ по дереву читателей, собранному руками
php example/certificates.php [URL] [--document]    # CertificatesController: план и SQL для запроса, с --document — документ (по умолчанию include=provider,detail,delivery,domains.logs)
php example/query-plan.php [--steps|--sql|--explain]  # дерево запроса из кода (без парсера) → план → документ; --steps — план после каждого шага
php example/query-tree.php                         # дерево запроса для include=provider,detail,delivery,domains.logs
php example/query-tree.php '/certificates?include=domains.logs&fields[certificate]=code'
php example/patch-document.php                     # запись POST/PATCH/DELETE на девяти сценариях: документ → дерево операций → план → исполнители, состояние базы до и после; транзакции откатываются
php example/route-select.php                       # чтение по вложенному адресу через все стадии: схема адреса → план → читатели → документ, пять исходов
php example/schema-select.php                      # чтение по схеме адреса: запрошенный узел, предки, разрешённые include (QuerySchemaChecker); семь запросов
php example/schema-tree.php                        # ПРОТОТИП схемы адреса (локальные копии классов): то, чего в src ещё нет, — ссылка принимает новую цель по lid (его `validate()` — прежний способ проверки правил; в src правило живёт в `insert()` владельца)
php example/resource-methods.php                   # ресурс пишет себя через UseCase приложения (InsertInterface, UpdateInterface, DeleteInterface): POST, PATCH, DELETE по вложенному маршруту через парсер, планировщик и WriterBuilder; вызовы UseCase и их SQL — в stderr
php example/aggregate-usecase.php                  # ПРОТОТИП: один UseCase на весь агрегат (топливная станция): корень получает операцию с детьми и создаёт всё сам; дерево собрано руками, своя схема в SQLite в памяти
php example/asset-resource.php                     # ПРОТОТИП, один файл: объект наблюдения — три обычных ресурса и их связи вместо полиморфного. `asset` (только чтение и изменение, `class` только читается) со связями 1:1 `vehicle` и `fuel_station`; создание — через ресурс вида (`POST /assets/vehicles`): его `insert()` (InsertInterface) вызывает UseCase создания; изменение части в `PATCH /assets/{id}` — `update()` корня и, по связи, `update()` части. Каркас: UseCase, `serialize()` машины и `update()` частей — заглушки
php example/table-description.php                  # НАБРОСОК: одна гипотетическая таблица `driver` (10 колонок) описана тремя слоями — классы атрибутов, сущность, ресурс с параметром `class` у атрибутов; две функции — ранний набросок работы с `class` (сверка описаний, проверка значений), в src это делает `AttributeObjectBuilder`
php example/source-document.php                    # чужие источники данных (в памяти), десять сценариев: чтение через SelectPlanner; запись — ресурс `note` вызывает источник из своих insert()/update()/delete()
php example/user-profile.php                       # условие сущности (getCondition()): три вида компонентов в одной таблице; атрибуты из JSON-колонки собирает serialize(), пишут insert()/update() ресурса компонента
php example/reference-update.php 2>sql.log         # ПРОТОТИП изменения цели ссылки 1:1 через владельца (account + employee через таблицу-посредника); механизм перенесён в src (Plan\Update\EntityThrowIfNotRelatedNode, UpdateReferenceJoinNode), файл остался со своими копиями узлов и написанным руками деревом операций
php example/file-merge-document.php [--explain]    # ручное дерево: таблица ← CSV-файл через MergeNestJoinReader
php example/polymorphic-document.php [--explain]   # ручное дерево с полиморфной связью: один ресурс — три JSON:API типа
php example/db/seed.php [количество сертификатов]  # пересоздать базу примера
```

| Где | Что |
|---|---|
| `example/db/` | SQLite база примера: схема, генератор данных, запросы `QUERY1`–`QUERY4`, `getPDO()`. |
| `example/Schema/DeclaredSchema.php` | Схема адреса «всё, что объявил ресурс» для примеров и тестов (`of()`, `ofAddress()`, `ofPath()`); в библиотеке такой схемы нет намеренно. |
| `example/Entity/`, `example/Resource/` | Сущности и ресурсы над базой примера. Записываемые ресурсы пишут себя через `MainTableWriter`. |
| `example/Database/` | Помощники примеров и фикстур тестов, не часть библиотеки: `MainTableWriter` и трейты `InsertsMainTable`, `UpdatesMainTable`, `DeletesMainTable`, `WithConnection` — простой SQL записи ресурса над одной таблицей (колонки связи и условие сущности в `WHERE`), чтобы фикстуры не повторяли одни и те же запросы; `SqlitePdo` — подключение, вырезающее блокировку строк из запросов для SQLite. |
| `example/Container/` | `ArrayContainer` — контейнер PSR-11 для примеров и тестов; `ExampleResources::getAll(PDO $pdo)` — объекты ресурсов примера (подключение — то, которым записываемые ресурсы пишут себя). |
| `example/Controller/CertificatesController.php` | Точка входа `GET /certificates`: `get($query)` — парсер по `CertificateResource`, планировщик и `ReaderBuilder::execute()`, возвращает `Document`; `plan($query)` — только план. |
| `test/JsonApiExceptionTest.php` | Общий интерфейс отказов клиенту: статус, причина (`ErrorReason`) и место у каждого исключения; нарушение ограничения базы — вид (`CHECK` в том числе) и имя ограничения по тексту PostgreSQL и SQLite. |
| `test/PlanTreeTest.php` | Запрос → план → `ReaderBuilder` → документ: совпадает с эталоном (с порядком), топология как у ручного дерева, повторное выполнение плана, фильтр, ветка 1:N внутри строки (`HashJoinReader`), ошибки сборки. |
| `test/Executor/Select/HashJoinReaderTest.php` | `HashJoinReader`: элемент на элемент `outer`, `null` проходит, связанные по ключу, пустая связь. |
| `test/Plan/Select/SelectWhereTest.php` | `WHERE` плана: фильтры владельца и 1-1 ресурса (`IS NULL OR`), именованные параметры, выполнение на SQLite примера; колонки фильтра и сортировки держат таблицы модели в FROM. |
| `test/EntityLock/EntityLockTest.php` | Параметр `lock` атрибута `#[Entity]`: родитель маршрута над сущностью с `RowLock::None` проверяется без `FOR KEY SHARE`, сущность без атрибута блокируется, `lock: false` сборщика выключает блокировку родителя; дети списка связи «один ко многим» над сущностью с `RowLock::None` читаются без `FOR UPDATE`, без атрибута — с ним; атрибут у чужого источника — ошибка описания. |
| `test/LinkEntity/LinkEntityTest.php` | Сущность-связка без первичного ключа: описание проходит `validate()`, ресурс читается через неё; связка основной таблицей модели и два первичных ключа — ошибки описания. |
| `test/ValueClass/ValueClassTest.php` | Класс значения атрибута (`class` в `#[ResourceAttribute]`): объекты в `AttributeValues` (перечисление, класс над одной колонкой, над двумя — по именам членов, дата), отказ 400 с указателем при разборе, `null` без объекта, ресурс, который пишет присланное значение, а не объект, приведение по `type` атрибута, ошибки описания. |
| `test/Schema/SchemaTest.php` | Адрес в схеме: запрошенный узел — последний с id, первый без id либо узел запрошенного ресурса; предки со связями от ближайшего, одна схема — два адреса; ошибки схемы — нет id, у предка не одна связь, связь не объявлена, узел другого ресурса, связь не по владению, чужой источник; идентификатор из адреса |
| `test/Schema/SchemaDocumentTest.php` | Схема в разборе: документ несёт только названные связи, неназванная — 400 и её `required` не действует, цель ссылки с `id` в схеме назначает адрес; при чтении — `include`, фильтр наличия связи и поле-ссылка только по узлам схемы (`QuerySchemaChecker`), планировщик глубже схемы не уходит, неназванная ссылка из полей убирается |
| `test/RelationshipFilter/ExistsFilterTest.php` | Фильтр по наличию связи 1-1 (`filter[driver][exists]=true`) на SQLite в памяти: запись `exists` в дереве, `EntitySharedInnerJoinNode` и `inner join` в SQL, две связи, вложенный путь, фильтр по атрибуту обязательной связи, соединение в CTE детей; отклонённые запросы (не подключена, `false`, другой оператор, «один ко многим») и ошибки написанного руками дерева. |
| `test/Route/RouteTest.php` | Маршрут при чтении на SQLite в памяти: путь к ресурсу (`data`-объект, 404 без запроса проверки), путь к коллекции под предками (условие предка в запросах детей и подключённых ресурсов, пустой список при существующем предке, 404 без предка), путь из трёх звеньев, путь не к корню дерева. |
| `test/Route/WriteRouteTest.php` | Маршрут при записи: путь становится звеньями `EntityRouteParentNode`, вставка под двумя предками, несошедшаяся цепочка — 404 до первой записи, id ресурса из пути сверяется с id операции. |
| `test/Executor/Select/ThrowIfNotFoundReaderTest.php` | Читатели маршрута: поток проходит без изменений и читается один раз, пустой поток — 404; запрос цепочки не выполняется, пока в коллекции есть ресурсы, пустая коллекция под существующей цепочкой — пустой список. |
| `test/Resource/JsonAttributeTest.php` | Тип `json` на SQLite в памяти: колонка разбирается при чтении (объект, пустой объект, список, `NULL`), метод ресурса пишет значение текстом JSON, не JSON в колонке — исключение, правила описания. |
| `test/Resource/WriteOnlyAttributeTest.php` | Атрибут «только запись» на SQLite в памяти: его нет в ответе и в SQL чтения, `fields`, `filter` и `sort` по нему — 400, запись и `required` работают, правила описания. |
| `test/Document/DateTimeFormatTest.php` | Формат `datetime` в документе: текст базы → RFC 3339 без пересчёта времени, значение без смещения и неразобранное значение; настройка `ReaderBuilder` (`DateTimeFormat::Database` — как в базе). |
| `test/Executor/Select/EntitySharedJoinReaderTest.php` | Соединение 1:1 в общей строке: три уровня (asset → vehicle → registration), пустой inner даёт `data: null`, отсутствующий главный ресурс среднего уровня проходит наверх как `null`. |
| `test/Executor/Select/SerializeReaderTest.php` | Сериализация по плану: ресурсы из запросов плана примера на SQLite совпадают с эталоном по атрибутам и связи `provider`; составной атрибут, приведение типов, связь по внешнему ключу, ключи, `null` у пустого `LEFT JOIN`. |
| `test/Executor/Select/RegisterReaderTest.php` | `RegisterReader`: повторный `type:id` даёт зарегистрированный объект, `null` проходит на своём месте, ресурсы попадают в реестр. |
| `test/Executor/Select/AscendingKeyReaderTest.php` | `AscendingKeyReader`: упорядоченный поток проходит без изменений (с `null`), строгий порядок отвергает повтор ключа, нестрогий — убывание; неупорядоченный `outer` слияния — исключение. |
| `test/Executor/Write/InvalidOperationTest.php` | Отказ операции правилом ресурса: метод своей записи читает состав документа (`hasChildren()`) и бросает `InvalidOperationException`; развилка места отвечает 400 с типом и именем ресурса. |
| `test/Parser/Write/WriteOperationTest.php` | `WriteOperation::hasChildren(name)`: дети названной связи; связь, которой нет в документе, пустая связь, ссылка на существующий ресурс, `KeepOperation` и `DeleteOperation` детей не дают. |
| `test/Parser/Write/WriteDocumentParserTest.php` | Парсер записи: дерево операций для `POST`, `PATCH` и `DELETE` (классы операций, порядок детей, признак замены), ошибки клиента со статусом и указателем. |
| `test/Parser/Write/OperationValuesTest.php` | Присланные значения операции: `AttributeValues` (присутствие имени, методы с проверкой типа, дата и время — `getDate()`/`getDateTime()`, 400 на значение не того типа, `LogicException` на неприсланное) и `ReferenceValues`. |
| `test/Parser/Write/RequiredTest.php` | Обязательные атрибуты и связи (`required`): полный документ принимается, неполный — 400 с указателем (атрибут, `null` в обязательном атрибуте при вставке, связь по внешнему ключу, связь по владению, ресурс из `included`, обязательное при изменении); `PATCH` может не присылать и удалять обязательное только при вставке; правила `validate()` для маски. |
| `test/Plan/Write/WritePlannerTest.php` | Планировщик записи: ветви места только для встреченных операций (листья `Manual…ResourceNode`, `KeepEntityNode`), связи в порядке объявления, узел замены под узлом связи и без него, сторож `WriteLinkedKeyNode`, колонка связи вне главной таблицы у оставленного ребёнка, объединение по корням, родитель вложенного маршрута, ресурс без `InsertInterface` — ошибка. |
| `test/Executor/Write/WriteExecutionTest.php` | Запись целиком на SQLite примера (транзакция с откатом; в базу пишут методы ресурсов примера): `PATCH` обеих таблиц модели и связей, неизменённые значения, отсутствующая строка необязательной таблицы, список связи как её полный состав (неназванный удаляется, оставленные не требуют места детей), замена пустым, чужой ребёнок — 404 до удаления, `POST` дерева, вложенный маршрут, `DELETE` с каскадом базы; сторож ключа-связи; нарушение ограничения базы в методе ресурса — 404, 409, 400, прочие ошибки базы как есть. |
| `test/Resource/ResourceAttributeTest.php` | Атрибуты ресурса строками `#[ResourceAttribute]`: порядок, дополнение из колонки сущности (`type`, `nullable`, `PRIMARY`), свой тип и `nullable: false`, атрибуты предка у наследника, ошибки записи. |
| `test/Model/EntityAttributeTest.php` | Колонки источника из `#[EntityAttribute]` над константами: порядок, все параметры, методы сущности поверх них, массив `COLUMNS` как вторая запись, ошибки смешения записей. |
| `test/Parser/QueryParserTest.php` | Парсер запроса: оператор `in` даёт список значений (пустой — 400), набор полей по умолчанию без атрибутов `OPTIONAL`, такой атрибут отдаётся по имени в `fields` и без запроса не попадает в SQL. |
| `test/Parser/QueryRequestTest.php` | Параметры запроса объектом: конструктор разбирает сырые значения параметров адреса, отказ по форме с именем параметра; объект как вход парсера. |
| `test/Plan/Select/ForeignDataPlanTest.php` | Чужой источник в плане чтения: отдельный лист `ForeignDataScanNode`, связь 1-1 вне общей строки (`HashOneJoinNode`), слияние по ориентации чтения, цепочка предков обрывается; документ через `ReaderBuilder` с аргументами маршрута, ребёнок без родителя пропускается. |
| `test/Plan/Write/ManualInsertTest.php` | Вставка методом ресурса (`InsertInterface`): узел `ManualInsertResourceNode` в плане, `ManualInsertResourceWriter` по плану вызывает `insert()` и возвращает ключи; ресурс без интерфейса не планируется. |
| `test/ReferenceInsert/ReferenceInsertTest.php` | Создание ресурса вместе с новой целью его ссылки 1:1 (`POST` аккаунта с новым сотрудником и его водителем, ключ связи в таблице-посреднике) на SQLite в памяти: парсер кладёт цель вставкой в связи, план — `InsertReferenceJoinNode`, цель пишется раньше владельца и приходит его `insert()` обычной ссылкой — так же, как существующая; существующая цель по `id` — по-прежнему ссылка; `lid` не в `included` — 400, цель без `InsertInterface` — 403, `ManyToOne` и `PATCH` — 400; отказ владельца после записи цели. |
| `test/ReferenceUpdate/ReferenceUpdateTest.php` | Изменение цели ссылки 1:1 через владельца (`PATCH` аккаунта с сотрудником в `included`, ключ связи в таблице-посреднике) на SQLite в памяти: парсер кладёт цель в `relationships`, планировщик ставит `EntityThrowIfNotRelatedNode` над `UpdateReferenceJoinNode`, свой сотрудник изменяется вместе с аккаунтом, чужой и несуществующий аккаунт — 404 до первого изменения, ресурсы с `UpdateInterface` вызываются только после проверки и без привязки; без `included` связь остаётся ссылкой, `ManyToOne` — всегда ссылка. |
| `test/Plan/Write/ManualWriteTest.php` | Изменение и удаление методом ресурса (`UpdateInterface`, `DeleteInterface`): узлы `ManualUpdateResourceNode` и `ManualDeleteResourceNode` в плане, исполнители по плану, пустые ключи — 404, список связи на ресурс с `DeleteInterface` удаляет неназванных детей методом ресурса через место ребёнка (в том числе пустой список; пустые ключи метода — 404; чужой названный ребёнок — 404 до первого вызова; над чужим источником — ошибка планирования), вложенный маршрут (колонка связи с id родителя доходит до методов, без родителя — 404 до вызова метода), фикстуры проходят `validate()`. |
| `test/ReplaceJoin/ReplaceJoinTest.php` | Связь «один ко многим» у существующего владельца: выбор узла по ресурсу детей; дети без `DeleteInterface` — полный список проходит, неполный — 403, пустой проходит только у владельца без детей, чужой — 404 раньше 403; дети с `DeleteInterface` — неназванных удаляет `delete()` их ресурса, полный список ничего не удаляет, пустой список и список из одних новых удаляют всех, чужой — 404 до первого удаления; `meta.op` — 400; вставленный владелец — его детей не читают; под одними новыми владельцами — обычный `WriteJoinNode`. |
| `test/EntityCondition/CompositeKeyTest.php` | Таблица с составным первичным ключом без суррогатной колонки (`pb_user_component`: аккаунт, компонент): компонент закрыт условием сущности, аккаунт — `PRIMARY` и `id` ресурса, настройки — колонка `json`; чтение с аккаунтом, изменение и удаление только своей строки, создание через аккаунт. |
| `test/EntityCondition/NullConditionTest.php` | Условие «колонка пуста» на SQLite в памяти: условие сущности `deleted_at IS NULL` / `IS NOT NULL` (список без удалённых строк, «действующая строка» связью 1-1, изменение и удаление удалённой строки — 404, колонку при вставке заполняет база), составное условие через `OR` остаётся в скобках в запросе записи, и оператор фильтра `null` (`Operator::IsNull`). |
| `test/EntityCondition/EntityConditionTest.php` | Условие сущности (`getCondition()`) на SQLite в памяти: две сущности над одной таблицей читаются одним запросом без размножения строк, вставка берёт вид из значения по умолчанию базы, изменение, удаление и замена не трогают строки вне сущности (условие в запросах библиотеки и в запросах методов ресурсов фикстур); маска `mode`. |
| `test/Executor/Select/NestJoinParentTest.php` | Ребёнок без родителя в `HashNestJoinReader` и `MergeNestJoinReader` пропускается, родители выходят все; `null` пропускается. |
| `test/DocumentTreeTest.php` | Дерево из `document.php` с константами ресурсов: документ совпадает с эталоном `test/Fixture/document.json`, каждый ресурс встречается один раз, связь по внешнему ключу без и с `include`, пустая доставка, топология `explain()`. |
