# Как выполняется обновление (PATCH): от документа до методов ресурсов

Отчёт описывает запись в `src/` (`Parser\Write`, `Plan\Write`, `Executor\Write` и соседние папки `Insert`, `Update`,
`Delete`) на одном запросе — сценарии 1 из `example/patch-document.php` (`PATCH /certificates/1`). Все деревья, ключи
и SQL ниже взяты из реального запуска:

```bash
php example/patch-document.php     # документ, дерево операций, план, дерево исполнителей, база до и после
```

Главное правило: **библиотека не выполняет `INSERT`, `UPDATE` и `DELETE`**. Каждую запись ресурса делает его
собственный метод — `insert()`, `update()`, `delete()` (`Resource\InsertInterface`, `UpdateInterface`,
`DeleteInterface`), то есть код приложения. Библиотека разбирает документ, строит план, вызывает методы в нужном
порядке с нужными ключами и сама выполняет только чтение (`SELECT`): родитель вложенного маршрута, дети владельца
при записи списка, текущий ребёнок заменяемой связи «к одному», оставленный ребёнок, принадлежность цели ссылки.

SQL пример не печатает (журнала запросов в библиотеке нет): запросы ниже сняты с того же сценария отдельным прогоном
на SQLite примера, и у каждого указано, чей он — «библиотека» (чтение) или «метод ресурса X» (запись). Запросы
записи принадлежат ресурсам примера: они пишут себя простым SQL через помощник примеров
`Example\Database\MainTableWriter` (трейты `InsertsMainTable`, `UpdatesMainTable`, `DeletesMainTable`,
`WithConnection`). Помощник — не часть библиотеки: в приложении на его месте сервисы и репозитории, и SQL у них свой.
Блокировку строк (`for update`) SQLite не понимает, её вырезает подключение примера (`Example\Database\SqlitePdo`);
в тексте она показана так, как уходит в PostgreSQL.

Источник правды — docblock классов в `src/`; этот файл — обзор по ним. Диаграммы написаны на Mermaid
(GitHub показывает их сразу, в PhpStorm нужно включить Mermaid в настройках Markdown).

## Содержание

1. [Конвейер целиком](#1-конвейер-целиком)
2. [Пример: запрос и база до него](#2-пример-запрос-и-база-до-него)
3. [Шаг 1. Парсер: документ → дерево операций](#3-шаг-1-парсер-документ--дерево-операций)
4. [Шаг 2. Планировщик: дерево операций → план](#4-шаг-2-планировщик-дерево-операций--план)
5. [Шаг 3. Сборщик: план → дерево исполнителей](#5-шаг-3-сборщик-план--дерево-исполнителей)
6. [Шаг 4. Выполнение: как данные идут по дереву](#6-шаг-4-выполнение-как-данные-идут-по-дереву)
7. [Другие ветви поведения](#7-другие-ветви-поведения)
8. [Ответ, транзакция, ошибки](#8-ответ-транзакция-ошибки)
9. [Карта классов](#9-карта-классов)

---

## 1. Конвейер целиком

Запрос проходит четыре стадии. Каждая превращает одно дерево в другое; база трогается только на последней — и
пишут в неё методы ресурсов, а не библиотека.

```mermaid
flowchart LR
    A["Документ JSON:API<br/>data + included"] -->|"UpdateDocumentParser::parse()"| B["Дерево операций<br/>объекты …Operation"]
    B -->|"WritePlanner::plan()"| C["План<br/>неизменяемые узлы …Node"]
    C -->|"WriterBuilder::getRoot()"| D["Дерево исполнителей<br/>…Writer"]
    D -->|"WriteRootWriter::execute()"| E["Вызовы методов ресурсов<br/>insert() / update() / delete()<br/>ключи корня"]
```

| стадия | вход | выход | что решает | трогает базу |
|---|---|---|---|---|
| парсер | документ, схема адреса (ресурс и id из маршрута) | дерево операций | что клиент просит сделать с каждым ресурсом; все ошибки формы документа 400/403/409 | нет |
| планировщик | дерево операций | план | какие узлы нужны и в каком порядке | нет |
| сборщик | план, корни дерева операций | дерево исполнителей | ничего: переводит узел плана в исполнитель один к одному | нет |
| выполнение | корень дерева операций | ключи корня | какой метод какого ресурса вызвать, с какой операцией и какими ключами родителя | да: запись — методы ресурсов, чтение — библиотека |

Три вида деревьев отличаются тем, что в них лежит:

- **дерево операций** — данные запроса: конкретные id, значения атрибутов, операция каждого ресурса (класс
  объекта);
- **план** — только форма: какие ресурсы и связи участвуют и какие операции бывают в каждом месте. Значений атрибутов
  и id операций в нём нет, поэтому один план годится для любого запроса той же формы (единственные значения в
  плане — id ресурсов пути вложенного маршрута);
- **дерево исполнителей** — план плюс объекты ресурсов из контейнера зависимостей и соединение с базой для чтения;
  строится на одно выполнение.

---

## 2. Пример: запрос и база до него

Ресурс точки входа — `CertificateWithDetailResource`: сертификат из двух таблиц
(`LeftJoin(certificates, certificate_details)`), со связями `provider` (внешний ключ), `delivery` (один к одному,
владение) и `domains` (один ко многим, владение). Все три ресурса сценария — `CertificateWithDetailResource`,
`DeliveryResource`, `DomainResource` — реализуют `InsertInterface`, `UpdateInterface` и `DeleteInterface`: их можно
создавать, изменять и удалять, и делают это их методы. `DeliveryResource` и `DomainResource` — над одной таблицей и
берут методы из трейтов помощника примеров; у сертификата из двух таблиц `insert()` и `update()` написаны руками.

**База до запроса** (сертификат 1):

| таблица | строки |
|---|---|
| `certificates` | `id 1, nominal 1000` |
| `certificate_details` | `certificate_id 1, buyer_email buyer1@example.com, recipient_name Мария Кузнецова` |
| `certificate_delivery_meta` | `certificate_id 1, delivery_channel EMAIL, is_sent 1` |
| `domains` | `1 green1.net (основной)`, `2 www.green1.net`, `3 cdn.green1.net` |

**Запрос** `PATCH /certificates/1`:

```json
{
  "data": {
    "type": "certificate",
    "id": "1",
    "attributes": {"nominal": "2500.00", "buyer_email": "new-buyer@example.com", "recipient_name": null},
    "relationships": {
      "delivery": {"data": {"type": "delivery", "lid": "del1"}},
      "domains": {"data": [
        {"type": "domain", "id": "1"},
        {"type": "domain", "id": "3"},
        {"type": "domain", "lid": "d1"}
      ]}
    }
  },
  "included": [
    {"type": "domain", "id": "3", "attributes": {"is_primary": true}},
    {"type": "domain", "lid": "d1", "attributes": {"domain_name": "new.green1.net", "is_primary": false}},
    {"type": "delivery", "lid": "del1", "attributes": {"delivery_channel": "SMS", "is_sent": false}}
  ]
}
```

Что клиент просит:

- у сертификата поменять `nominal` (таблица `certificates`), `buyer_email` и обнулить `recipient_name`
  (таблица `certificate_details`);
- доставку заменить новой (`lid` — локальный идентификатор нового ресурса, сам ресурс лежит в `included`);
- список `domains` — полный состав связи после запроса: домен 1 оставить как есть, домен 3 сделать основным,
  добавить новый домен `d1`. Домен 2 не назван, значит его надо удалить.

---

## 3. Шаг 1. Парсер: документ → дерево операций

`UpdateDocumentParser::parse(document, schema)`, схема адреса — сертификат с `id` 1.

Документ плоский: все связанные ресурсы лежат в `included`, а в связях — только ссылки. Парсер находит для каждой
ссылки её ресурс и сразу создаёт операцию — объект одного из четырёх классов:

| класс | что значит | данные |
|---|---|---|
| `InsertOperation` | вставить новый ресурс | `lid` (или ничего), атрибуты, связи |
| `UpdateOperation` | изменить существующий | `id`, атрибуты, связи |
| `KeepOperation` | оставить ребёнка, только проверить | `id` |
| `DeleteOperation` | удалить | `id` |

`DeleteOperation` из документа `PATCH` не получается: в нём нет способа назвать ребёнка «на удаление». Удаляемый
ребёнок — тот, которого в списке нет, и находит его не парсер, а выполнение: исполнитель связи читает детей
владельца и сам создаёт `DeleteOperation` на каждого неназванного (раздел 6.3, шаг 4).

Объекты документа дальше парсера не идут. Весь документ проверяется до первого запроса в базу.

### 3.1. Корень

| проверка | в примере | при нарушении |
|---|---|---|
| `data` — один объект | да | 400 |
| `data.type` — тип ресурса точки входа | `certificate` | 409 |
| `data.id` равен id из маршрута | `1` | 409 |

### 3.2. Индекс `included`

Каждый ресурс `included` получает ключ `тип:id:<id>` или `тип:lid:<lid>`:

| ключ | откуда | указатель для ошибок |
|---|---|---|
| `domain:id:3` | `included[0]` | `/included/0` |
| `domain:lid:d1` | `included[1]` | `/included/1` |
| `delivery:lid:del1` | `included[2]` | `/included/2` |

Повтор ключа (в том числе совпадение с корнем `certificate:id:1`) — 400.

### 3.3. Обход корня

Корень существует, поэтому его операция — `UpdateOperation`. Проверяется, что ресурс можно изменять: он реализует
`Resource\UpdateInterface` (`AbstractResource::isMethodAllowed()`), иначе 403. Интерфейс — и разрешение, и способ:
отдельной маски разрешённых методов у ресурса нет, ресурс без интерфейсов записи только читается. Затем атрибуты и
связи.

**Атрибуты.** Каждый должен быть известен, не быть первичным ключом и не быть только для чтения; `null` допустим только
у атрибута с `nullable`. `recipient_name: null` проходит (`nullable`), `code: null` дал бы 400 (`code can not be
null`). Форму и тип значения парсер не проверяет: значение читает метод ресурса (раздел 7.2).

**Связь `delivery`** — один к одному, ключ на стороне сертификата (владение). Операцию даёт форма ссылки:

| ссылка | значение | в примере |
|---|---|---|
| `{type, lid}` + ресурс в `included` | заменить: текущую удалить, новую вставить | да |
| `{type, id}` + ресурс в `included` | изменить текущую | |
| `{type, id}` | оставить, только проверить | |
| `null` | удалить текущую | |

Ссылка `delivery:lid:del1` найдена в индексе и помечена использованной. Замена удаляет текущую доставку, поэтому
проверяется, что `DeliveryResource` реализует `DeleteInterface` (иначе 403); новый ресурс разбирается рекурсивно в
`InsertOperation` (проверяется `InsertInterface`). Связь получает `replace: true`.

**Связь `domains`** — один ко многим, владение. Список такой связи — всегда её полный состав. У владельца, который
уже есть в базе, связь получает `replace: true`: детей, которых в списке нет, быть не должно. По элементам:

| элемент | в `included` | операция | проверка возможности |
|---|---|---|---|
| `{domain, id 1}` | нет | `KeepOperation` | — |
| `{domain, id 3}` | да, `/included/0` | `UpdateOperation` | `UpdateInterface` |
| `{domain, lid d1}` | да, `/included/1` | `InsertOperation` | `InsertInterface` |

Все случаи выражаются формой списка:

| что нужно | как прислать |
|---|---|
| оставить ребёнка | назвать `{type, id}` |
| изменить | назвать `{type, id}` и положить ресурс в `included` |
| добавить | назвать `{type, lid}` и положить ресурс в `included` |
| удалить | не называть |
| убрать всех | пустой список |
| не трогать связь | не присылать её |

Пометок операции у элементов нет: `meta.op` в идентификаторе — 400. Можно ли удалять домены (реализует ли
`DomainResource` `DeleteInterface`), парсер здесь не проверяет: удалит ли список кого-нибудь, видно только по базе.
Это решает выполнение (раздел 7.1).

### 3.4. Порядок детей

Дети связи сортируются по порядку выполнения: оставленные и изменённые → вставки. В примере порядок документа
«1, 3, d1» уже такой. Удаление неназванных выполнение делает раньше всех детей, поэтому значение уникальной колонки,
освобождённое удалением, можно занять новым ребёнком в том же запросе.

### 3.5. Все ресурсы использованы

Каждый ресурс `included` должен быть использован ровно один раз. Неиспользованный — 400 (`is not referenced from
data`); вторая ссылка на тот же ресурс, из другой связи или от другого родителя, — тоже 400 (`is linked more than
once`). Поэтому результат — дерево: у ресурса один родитель, циклов нет.

### 3.6. Результат: дерево операций

Так его печатает `example/patch-document.php`:

```
UpdateOperation CertificateWithDetailResource id:1 {"nominal":"2500.00","buyer_email":"new-buyer@example.com","recipient_name":null}
    RelationshipOperation delivery, replace: true
        InsertOperation DeliveryResource lid:del1 {"delivery_channel":"SMS","is_sent":false}
    RelationshipOperation domains, replace: true
        KeepOperation DomainResource id:1
        UpdateOperation DomainResource id:3 {"is_primary":true}
        InsertOperation DomainResource lid:d1 {"domain_name":"new.green1.net","is_primary":false}
```

Это дерево объектов. Корень в виде кода:

```php
new UpdateOperation(
    resource: CertificateWithDetailResource::class,
    identity: new PersistentIdentity(id: 1),
    attributes: new AttributeValues(/* nominal, buyer_email, recipient_name: null */),
    references: new ReferenceValues(/* пусто */),   // связи по внешнему ключу: имя → PersistentIdentity | null
    relationships: [                     // связи по владению: имя → RelationshipOperation
        'delivery' => new RelationshipOperation(replace: true, children: [/* InsertOperation del1 */]),
        'domains' => new RelationshipOperation(replace: true, children: [/* Keep 1, Update 3, Insert d1 */]),
    ],
)
```

| что | где лежит | значение |
|---|---|---|
| операция | класс объекта | `InsertOperation`, `UpdateOperation`, `KeepOperation` или `DeleteOperation` |
| имя ресурса | `identity` | `PersistentIdentity` (`id`) у существующего, `LocalIdentity` (`lid`) или `null` у нового |
| признак замены | `RelationshipOperation::$replace` | `true` — владелец уже есть в базе, и детей, которых нет в списке, быть не должно |
| дети связи | `RelationshipOperation::$children` | операции в порядке выполнения |

Типы не дают собрать невозможное: у изменения, проверки и удаления имя — всегда `id`, у вставки — только `lid`.
Места в документе (JSON Pointer) в дереве нет: ошибку формы документа парсер отдаёт сам, а ошибка выполнения
называет ресурс типом и `id`.

Связь один к одному парсер отдаёт тем же списком `children` — из одной операции или пустым.

---

## 4. Шаг 2. Планировщик: дерево операций → план

`WritePlanner::plan(CertificateWithDetailResource::class, statements: [корень])`.

Планировщик смотрит только на форму дерева операций: какие связи присутствуют и какие операции встречаются. Значения
атрибутов и id он не читает.

**Место** — ресурс вместе со всеми его операциями в одной позиции дерева: корень; все дети связи `delivery`; все дети
связи `domains`. Для каждого места строится один узел, как бы много элементов в нём ни было.

### 4.1. Построение по шагам

**Шаг 1. Место корня.** Операция одна, `UpdateOperation`. Создаётся узел-развилка с одной ветвью `update`:

```
WriteOperationNode (resource: CertificateWithDetailResource)
    update: ManualUpdateResourceNode (resource: CertificateWithDetailResource)
```

Ветвей `add` (для `InsertOperation`), `keep` (для `KeepOperation`) и `remove` (для `DeleteOperation`) нет: таких
операций у корня нет. Ветвь `update` исполняет только `UpdateOperation`.

**Шаг 2. Лист ветви.** У ветви записи лист один — вызов метода ресурса:

| ветвь | операция | лист | что за ним |
|---|---|---|---|
| `add` | `InsertOperation` | `ManualInsertResourceNode` | метод `insert()` ресурса (`Resource\InsertInterface`) |
| `update` | `UpdateOperation` | `ManualUpdateResourceNode` | метод `update()` (`Resource\UpdateInterface`) |
| `remove` | `DeleteOperation` | `ManualDeleteResourceNode` | метод `delete()` (`Resource\DeleteInterface`) |
| `keep` | `KeepOperation` | `KeepEntityNode` | запрос библиотеки: ребёнка только ищут |

Под листом нет ни таблиц, ни источника данных: сертификат лежит в двух таблицах (`certificates` и
`certificate_details`), но план об этом не знает. Как разложить операцию по таблицам, решает метод `update()`
ресурса. Ресурс без интерфейса операции в такой ветви — `LogicException` при построении плана (до планировщика такой
документ не доходит: парсер отвечает 403).

Ветви `update`, `keep` и `remove` оборачиваются в сторожа `WriteLinkedKeyNode`, когда первичный ключ ресурса сам
является колонкой связи с родителем (`delivery.certificate_id`): id операции обязан совпасть с ключом родителя. В
сценарии 1 сторожа нет: у доставки только ветвь `add`.

**Шаг 3. Связь `delivery`.** Связи обходятся в порядке объявления в `getRelationships()` ресурса: `provider`, `delivery`,
`domains`. `provider` — связь по внешнему ключу: ссылку получает метод ресурса вместе с атрибутами (`references`
операции), узла у неё нет. `delivery` в документе есть. Это связь «к одному», и для неё планировщик решает два
вопроса по очереди.

*Заменяется ли связь целиком?* Да: у `delivery` стоит `replace: true`. Построенное дерево оборачивается в узел
замены — он найдёт текущую доставку и удалит её методом `delete()` её ресурса:

```
EntityManualReplaceNode (name: "delivery", relation: ["id","certificate_id"], child_resource: DeliveryResource)
    input: WriteOperationNode (resource: CertificateWithDetailResource) …       ← всё из шагов 1–2
```

*Есть ли у связи дети?* Да, один. Результат оборачивается в узел связи — он передаст ребёнка дальше:

```
WriteJoinNode (name: "delivery", relation: ["id","certificate_id"])
    parent: EntityManualReplaceNode (name: "delivery") …               ← узел замены над сертификатом
    child:  WriteOperationNode (resource: DeliveryResource)
        add: ManualInsertResourceNode (resource: DeliveryResource)
```

`child` — место детей связи. Операция одна, `InsertOperation`, поэтому ветвь одна. Узел замены стоит внутри `parent`,
поэтому удаление выполнится после записи сертификата, но до вставки новой доставки.

**Шаг 4. Связь `domains`.** Это связь «один ко многим», и её прислал владелец, который уже есть в базе
(`replace: true`). Для такой связи ставится один узел: он и передаёт детей, и приводит состав связи к списку.
Отдельного узла замены под ним нет. Какой именно узел, решает ресурс детей:

| ресурс детей | узел | что будет с ребёнком, которого клиент не назвал |
|---|---|---|
| реализует `DeleteInterface` | `EntityManualReplaceJoinNode` | удалит метод `delete()` ресурса |
| не реализует | `EntityThrowIfUnlistedJoinNode` | отказ 403 |

`DomainResource` реализует `DeleteInterface` — первый случай:

```
EntityManualReplaceJoinNode (name: "domains", relation: ["id","certificate_id"], resource: DomainResource)
    parent: WriteJoinNode (name: "delivery") …                         ← всё из шага 3
    child:  WriteOperationNode (resource: DomainResource)
        add:    ManualInsertResourceNode (resource: DomainResource)
        update: ManualUpdateResourceNode (resource: DomainResource)
        remove: ManualDeleteResourceNode (resource: DomainResource)
```

`child` — место детей, с которыми надо что-то сделать: новых (`add`), изменяемых (`update`) и удаляемых
(`remove`). Оставленный домен 1 (`KeepOperation`) в него не уходит, поэтому ветви `keep` нет: его принадлежность
проверит сам узел связи. Ветвь `remove` у этого узла есть всегда, хотя `DeleteOperation` в документе нет: операции
удаления неназванных детей создаёт исполнитель узла при выполнении и отправляет их в это же место. Поэтому место
детей у `EntityManualReplaceJoinNode` есть всегда, даже при пустом списке. Узел при этом один: будь в списке сто
доменов, план был бы тем же.

**Шаг 5. Корень плана.** Сверху ставится `WriteRootNode`. У вложенного маршрута в нём был бы ещё узел проверки
родителя (`EntityRouteParentNode`, сценарий 4); здесь маршрут не вложенный.

### 4.2. Как меняется форма дерева

В дереве операций связи лежат **внутри** операции. В плане узел связи стоит **над** ресурсом, а связи одного владельца
вытянуты в цепочку слева направо («левый глубокий список»):

```
дерево операций (данные)                  план (форма)

certificate                               WriteRootNode
├── delivery (замена)                     └── EntityManualReplaceJoinNode domains
│   └── del1                                  ├── parent: WriteJoinNode delivery
└── domains (полный состав)                   │   ├── parent: EntityManualReplaceNode delivery
    ├── 1                                     │   │   └── input: WriteOperationNode certificate
    ├── 3                                     │   └── child:  WriteOperationNode delivery
    └── d1                                    └── child:  WriteOperationNode domain
```

Зачем цепочка: верхний узел сначала вызывает нижний (`parent`), получает от него ключи владельца и только потом пишет
своих детей. Порядок записи читается снизу вверх: сертификат → удаление прежней доставки → новая доставка → удаление
неназванных доменов → домены из документа. Это порядок объявления связей в
ресурсе, а не порядок в документе.

### 4.3. Итоговый план

Так его печатает `example/patch-document.php`:

```
WriteRootNode
    input: EntityManualReplaceJoinNode (name: "domains", relation: ["id","certificate_id"], resource: DomainResource)
        parent: WriteJoinNode (name: "delivery", relation: ["id","certificate_id"])
            parent: EntityManualReplaceNode (name: "delivery", relation: ["id","certificate_id"], child_resource: DeliveryResource)
                input: WriteOperationNode (resource: CertificateWithDetailResource)
                    update: ManualUpdateResourceNode (resource: CertificateWithDetailResource)
            child: WriteOperationNode (resource: DeliveryResource)
                add: ManualInsertResourceNode (resource: DeliveryResource)
        child: WriteOperationNode (resource: DomainResource)
            add: ManualInsertResourceNode (resource: DomainResource)
            update: ManualUpdateResourceNode (resource: DomainResource)
            remove: ManualDeleteResourceNode (resource: DomainResource)
```

```mermaid
flowchart TD
    R["WriteRootNode"] --> JD["EntityManualReplaceJoinNode<br/>domains"]
    JD -->|parent| JV["WriteJoinNode<br/>delivery"]
    JD -->|child| OD["WriteOperationNode<br/>DomainResource"]
    JV -->|parent| RV["EntityManualReplaceNode<br/>delivery"]
    RV -->|input| OC["WriteOperationNode<br/>CertificateWithDetailResource"]
    JV -->|child| OV["WriteOperationNode<br/>DeliveryResource"]
    OC -->|update| UC["ManualUpdateResourceNode<br/>CertificateWithDetailResource"]
    OV -->|add| IV["ManualInsertResourceNode<br/>DeliveryResource"]
    OD -->|add| ID["ManualInsertResourceNode<br/>DomainResource"]
    OD -->|update| UD["ManualUpdateResourceNode<br/>DomainResource"]
    OD -->|remove| DD["ManualDeleteResourceNode<br/>DomainResource"]
```

### 4.4. Что в план не попадает

План описывает, что в месте **бывает**; для какого элемента — говорят данные.

| остаётся данными | что из этого есть в плане | почему не всё |
|---|---|---|
| операция элемента (класс операции) | ветви `add` / `update` / `keep` / `remove` места | один узел места обслуживает все элементы; ветвь выбирается по элементу |
| признак замены (`RelationshipOperation::$replace`) | вид узла связи | место одно на всех владельцев: через него могут пройти и существующий владелец, и только что вставленный |
| существует ли уже владелец (класс его операции) | ничего | для вставленного владельца узел связи детей в базе не ищет: их там нет |
| id и значения атрибутов | ничего | план не зависит от значений |
| таблицы ресурса, его SQL | ничего | запись — дело метода ресурса; план знает только, что метод надо вызвать |

Формы связи в плане:

| связь и документ | узлы связи |
|---|---|
| «один ко многим», владелец уже есть в базе, детей можно удалять | `EntityManualReplaceJoinNode`; место детей есть всегда и всегда с ветвью `remove` |
| «один ко многим», владелец уже есть в базе, детей удалять нельзя | `EntityThrowIfUnlistedJoinNode`; места детей нет, если отправлять в него нечего |
| «один ко многим», все владельцы места новые (POST, вставленный ребёнок) | только `WriteJoinNode` |
| «к одному»: замена через `lid` | `EntityManualReplaceNode` под `WriteJoinNode` |
| «к одному»: `{id}` — оставить или изменить | только `WriteJoinNode` |
| «к одному»: `null` | только `EntityManualReplaceNode` — детей нет, передавать нечего |

Список из одних оставленных детей и пустой список показывают сценарии 8 и 9 в `example/patch-document.php`: в
обоих у места детей связи `domains` одна ветвь — `remove`.

У POST ни узла замены, ни узлов `Entity…JoinNode` не бывает (у нового ресурса нечего удалять): в его плане только
`WriteJoinNode` и `WriteOperationNode` с одной ветвью `add` → `ManualInsertResourceNode` (сценарий 3).

---

## 5. Шаг 3. Сборщик: план → дерево исполнителей

`WriterBuilder(pdo, lock, container)->getRoot(plan, statements: [корень])`.

Сборщик ничего не решает: каждый узел плана превращается в исполнитель с тем же именем (`…Node` → `…Writer`) и той же
формой. Добавляется только то, чего в плане нет:

| добавляется | куда |
|---|---|
| объект ресурса из контейнера зависимостей (PSR-11) | исполнителям, которые вызывают его метод: `insert()`, `update()`, `delete()`. Берётся всегда из контейнера; ресурса там нет или он без интерфейса операции — ошибка при сборке |
| соединение с базой (`PDO`) | только исполнителям, которые читают: проверка родителя маршрута, дети владельца, текущий ребёнок связи «к одному», оставленный ребёнок, цель ссылки |
| корни дерева операций | `WriteRootWriter` |
| флаг `lock` (`FOR KEY SHARE`; в SQLite выключен) | проверке родителя вложенного маршрута |

Соединение, которым пишут методы ресурсов, сборщик им не передаёт: ресурс получает свои зависимости в конструкторе от
контейнера приложения (в примере — `new DomainResource(pdo: $pdo)`, трейт `WithConnection`). Чтобы запись и чтения
библиотеки шли в одной транзакции, это должно быть одно и то же соединение.

| узел плана | исполнитель | что делает | запросы |
|---|---|---|---|
| `WriteRootNode` | `WriteRootWriter` | запускает дерево для каждого корня | — |
| `EntityRouteParentNode` | `EntityRouteParentWriter` | вложенный маршрут: до первой записи проверяет, что родитель есть | библиотека: один `SELECT` |
| `WriteJoinNode` | `WriteJoinWriter` | владелец, затем его дети с ключом владельца | — |
| `EntityManualReplaceJoinNode` | `EntityManualReplaceJoinWriter` | связь «один ко многим»: владелец; чтение его детей с блокировкой; названный не из них — 404; на каждого неназванного — `DeleteOperation` в место детей; дети из документа | библиотека: один `SELECT` |
| `EntityThrowIfUnlistedJoinNode` | `EntityThrowIfUnlistedJoinWriter` | то же, но удаления нет: неназванный ребёнок — отказ 403 (раздел 7.1) | библиотека: один `SELECT` |
| `EntityManualReplaceNode` | `EntityManualReplaceWriter` | связь «к одному»: владелец, затем поиск его текущего ребёнка и `delete()` ресурса ребёнка | библиотека: один `SELECT`; удаление — метод ресурса |
| `WriteOperationNode` | `WriteOperationWriter` | развилка по классу операции; пустые ключи изменения, поиска, удаления → 404; отказы и `PDOException` метода ресурса → ошибки клиента (раздел 8) | — |
| `ManualInsertResourceNode` | `ManualInsertResourceWriter` | лист: `$resource->insert(операция, $link)` → ключи | метод ресурса |
| `ManualUpdateResourceNode` | `ManualUpdateResourceWriter` | лист: `$resource->update(операция, $link)` → ключи | метод ресурса |
| `ManualDeleteResourceNode` | `ManualDeleteResourceWriter` | лист: `$resource->delete(операция, $link)` → ключи | метод ресурса |
| `KeepEntityNode` | `KeepEntityWriter` | оставленного ребёнка связи «к одному» только ищут (`KeepOperation`) | библиотека: один `SELECT` |
| `WriteLinkedKeyNode` | `WriteLinkedKeyWriter` | сторож над ветвью `update`/`keep`/`remove`: первичный ключ ресурса — колонка связи, id операции обязан совпасть с ключом родителя, иначе пустые ключи без запроса | — |

Исполнители `Manual…ResourceWriter` проверяют только ответ метода: в ключах должен быть первичный ключ ресурса (у
изменения и удаления — либо он, либо пусто), иначе `LogicException`.

Дерево исполнителей примера (форма та же, что у плана; так его печатает `example/patch-document.php`):

```
WriteRootWriter (statements: 1)
    root: EntityManualReplaceJoinWriter (name: "domains", relation: ["id","certificate_id"], resource: DomainResource)
        parent: WriteJoinWriter (name: "delivery", relation: ["id","certificate_id"])
            parent: EntityManualReplaceWriter (name: "delivery", relation: ["id","certificate_id"], child_resource: DeliveryResource)
                input: WriteOperationWriter (resource: CertificateWithDetailResource)
                    update: ManualUpdateResourceWriter (resource: CertificateWithDetailResource)
            child: WriteOperationWriter (resource: DeliveryResource)
                add: ManualInsertResourceWriter (resource: DeliveryResource)
        child: WriteOperationWriter (resource: DomainResource)
            add: ManualInsertResourceWriter (resource: DomainResource)
            update: ManualUpdateResourceWriter (resource: DomainResource)
            remove: ManualDeleteResourceWriter (resource: DomainResource)
```

---

## 6. Шаг 4. Выполнение: как данные идут по дереву

### 6.1. Правило движения

У каждого исполнителя один метод (контракт `Executor\PushExecutorInterface`):

```php
push(WriteOperation $operation, array $link = []): array   // возвращает ключи
```

Дерево одноуровневое — уровень ресурсов. Уровня таблиц под ним нет: лист передаёт операцию и `$link` в метод ресурса
с той же формой —

```php
insert(InsertOperation $operation, array $link): array
update(UpdateOperation $operation, array $link): array
delete(DeleteOperation $operation, array $link): array
```

- **вниз** идут операция из дерева операций и `$link` — колонки связи от родителя (`[certificate_id => 1]`);
- **вверх** возвращаются ключи строки (`[id => 1]`): первичный ключ и колонки, за которые держатся дети, — то, что
  вернул метод ресурса;
- пустые ключи значат «строки нет». На уровне развилки это превращается в 404.

Общего контекста нет: всё, что узлу и методу нужно знать о родителе, приходит в `$link`.

### 6.2. Последовательность вызовов

`RES` — методы ресурсов (код приложения; в примере — через помощник `MainTableWriter`). Стрелки от исполнителей
прямо в базу — чтения библиотеки.

```mermaid
sequenceDiagram
    participant R as WriteRootWriter
    participant JD as EntityManualReplaceJoinWriter domains
    participant JV as WriteJoinWriter delivery
    participant RV as EntityManualReplaceWriter delivery
    participant OC as WriteOperationWriter certificate
    participant OV as WriteOperationWriter delivery
    participant OD as WriteOperationWriter domain
    participant RES as Методы ресурсов
    participant DB as База

    R->>JD: push(сертификат, link пуст)
    JD->>JV: push(сертификат)
    JV->>RV: push(сертификат)
    RV->>OC: push(сертификат)
    Note over OC: UpdateOperation, ветвь update
    OC->>RES: CertificateWithDetailResource update()
    RES->>DB: SELECT 1 FROM certificates, id = 1
    RES->>DB: UPDATE certificates
    RES->>DB: UPDATE certificate_details
    RES-->>OC: ключи, id = 1
    OC-->>RV: ключи сертификата, id = 1

    Note over RV: delivery, replace = true
    RV->>DB: SELECT certificate_id FROM certificate_delivery_meta, certificate_id = 1
    DB-->>RV: 1
    RV->>RES: DeliveryResource delete(1, link certificate_id = 1)
    RES->>DB: DELETE certificate_delivery_meta
    RV-->>JV: ключи сертификата
    JV->>OV: push(del1, link certificate_id = 1)
    Note over OV: InsertOperation, ветвь add
    OV->>RES: DeliveryResource insert()
    RES->>DB: INSERT certificate_delivery_meta
    RES-->>OV: ключи, certificate_id = 1
    JV-->>JD: ключи сертификата

    Note over JD: domains, владелец уже был в базе
    JD->>DB: SELECT id FROM domains, certificate_id = 1, FOR UPDATE
    DB-->>JD: 1, 2, 3
    Note over JD: названы 1 и 3 — оба свои, не назван 2
    JD->>OD: push(DeleteOperation 2, link certificate_id = 1)
    Note over OD: ветвь remove
    OD->>RES: DomainResource delete()
    RES->>DB: DELETE domains, id = 2 и certificate_id = 1
    Note over JD: домен 1 оставлен — в место детей не уходит
    JD->>OD: push(домен 3, link certificate_id = 1)
    Note over OD: UpdateOperation, ветвь update
    OD->>RES: DomainResource update()
    RES->>DB: SELECT 1 FROM domains, id = 3 и certificate_id = 1
    RES->>DB: UPDATE domains, id = 3 и certificate_id = 1
    JD->>OD: push(d1, link certificate_id = 1)
    Note over OD: InsertOperation, ветвь add
    OD->>RES: DomainResource insert()
    RES->>DB: INSERT domains
    RES-->>OD: ключи, id = 53
    JD-->>R: ключи сертификата
```

### 6.3. Шаг за шагом с SQL

Вызов спускается по цепочке `parent` до самого низа, и запись начинается оттуда. У каждого запроса указано, чей он:
**библиотека** — чтение, которое выполняет исполнитель; **метод ресурса X** — запись, которую выполняет код ресурса
(здесь — помощник примеров; в приложении этот SQL будет другим, библиотеке важны только возвращённые ключи).

**1. Сертификат: спуск до листа.** `WriteRootWriter` → `EntityManualReplaceJoinWriter(domains)` →
`WriteJoinWriter(delivery)` → `EntityManualReplaceWriter(delivery)` → `WriteOperationWriter(certificate)`. Узлы связи
и замены сначала передают операцию вниз, ничего не делая. Развилка видит `UpdateOperation` и отдаёт её ветви
`update`; лист `ManualUpdateResourceWriter` вызывает

```php
$resource->update(operation: /* UpdateOperation id:1 */, link: [])   // CertificateWithDetailResource
```

У корня `$link` пуст: родителя нет.

**2. Метод `update()` сертификата.** Он написан руками, потому что ресурс лежит в двух таблицах. Сначала ищет строку
сертификата по id и `$link` — так метод отличает «нечего менять» от «строки нет»:

```sql
-- 1. метод ресурса CertificateWithDetailResource
select 1 from certificates where id = :key_id
-- {"key_id":1} → строка есть
```

Затем раскладывает присланное по таблицам: `nominal` — колонка `certificates`, `buyer_email` и `recipient_name` —
колонки `certificate_details`. В строку попадают только присланные атрибуты. `null` — такое же значение, как
остальные: важно присутствие ключа.

```sql
-- 2. метод ресурса CertificateWithDetailResource
update certificates set nominal = :set_nominal where id = :key_id returning 1
-- {"key_id":1,"set_nominal":"2500.00"}

-- 3. метод ресурса CertificateWithDetailResource
update certificate_details set buyer_email = :set_buyer_email, recipient_name = :set_recipient_name
where certificate_id = :key_certificate_id returning 1
-- {"key_certificate_id":1,"set_buyer_email":"new-buyer@example.com","set_recipient_name":null}
```

Строка деталей нашлась, вставка не нужна (раздел 7.2). Метод возвращает ключи — это и есть ключи корня:

```json
{"id": 1}
```

**3. Связь `delivery`.** Ключи вернулись в `EntityManualReplaceWriter(delivery)`. Он берёт из них ключ владельца
(`id = 1`, колонка `relation[0]`). У связи `replace: true`, поэтому текущего ребёнка надо удалить. Найти его — дело
библиотеки:

```sql
-- 4. библиотека (EntityManualReplaceWriter)
select certificate_id from certificate_delivery_meta where certificate_id = :parent_key order by certificate_id
-- {"parent_key":1} → [{"certificate_id":1}]
```

Удалить — дело ресурса ребёнка: на найденную строку исполнитель вызывает
`DeliveryResource::delete(DeleteOperation(id: 1), link: [certificate_id => 1])` — тот же вызов, что при
`DELETE /…/{id}`:

```sql
-- 5. метод ресурса DeliveryResource
delete from certificate_delivery_meta where certificate_id = :key_certificate_id returning 1
-- {"key_certificate_id":1}
```

Первичный ключ доставки и колонка связи — одна и та же колонка, поэтому условие одно. Если бы доставки не было,
метод не вызывался бы — это не ошибка.

Узел замены возвращает ключи сертификата без изменений в `WriteJoinWriter(delivery)`. Тот отправляет ребёнка в
`child` с `link = {certificate_id: 1}` (колонка `relation[1]`). Развилка видит `InsertOperation`, лист
`ManualInsertResourceWriter` вызывает `DeliveryResource::insert()`:

```sql
-- 6. метод ресурса DeliveryResource
insert into certificate_delivery_meta (delivery_channel, is_sent, certificate_id)
values (:delivery_channel, :is_sent, :certificate_id) returning certificate_id
-- {"delivery_channel":"SMS","is_sent":0,"certificate_id":1} → 1
```

Колонка `certificate_id` взята из `$link`: в документе её нет, записать её — обязанность метода. Узел связи
возвращает вверх ключи сертификата без изменений.

**4. Связь `domains`.** Ключи пришли в `EntityManualReplaceJoinWriter(domains)`. Он берёт из них ключ владельца
(`id = 1`) и делает три вещи по порядку.

*Читает детей владельца* — один запрос на всю связь, при любой длине списка:

```sql
-- 7. библиотека (EntityManualReplaceJoinWriter)
select id from domains where certificate_id = :parent_key order by id for update
-- {"parent_key":1} → [{"id":1},{"id":2},{"id":3}]
```

Прочитанные строки заблокированы до конца транзакции: другой запрос не изменит и не удалит их, пока идёт запись.
(В SQLite примера `for update` из запроса вырезан.)

*Сверяет со списком*, без запросов. Названные (дети, которых клиент прислал с `id`) — 1 и 3:

| сравнение | результат | что это значит |
|---|---|---|
| названные, которых нет среди детей владельца | пусто | все названные свои; иначе 404 до любого удаления |
| дети владельца, которых не назвали | 2 | их надо удалить |

*Удаляет неназванных* — не своим запросом: на каждого создаёт `DeleteOperation` и отправляет её в место детей с той
же привязкой `link = {certificate_id: 1}`. Развилка отдаёт операцию ветви `remove`, лист
`ManualDeleteResourceWriter` вызывает `DomainResource::delete()`:

```sql
-- 8. метод ресурса DomainResource
delete from domains where id = :key_id and certificate_id = :key_certificate_id returning 1
-- {"key_id":2,"key_certificate_id":1}
```

Вызовов столько, сколько неназванных детей. Пустые ключи от `delete()` здесь — ошибка 404, как при любом удалении:
эту строку узел только что прочитал и заблокировал.

Затем дети из документа идут в `child` по порядку, каждый с `link = {certificate_id: 1}`. Домен 1 только назван
(`KeepOperation`) — в `child` он не уходит: его принадлежность уже проверена чтением выше, отдельного запроса на
него нет.

```sql
-- домен 3, UpdateOperation → DomainResource::update()
-- 9. метод ресурса DomainResource
select 1 from domains where id = :key_id and certificate_id = :key_certificate_id
-- {"key_id":3,"key_certificate_id":1} → строка есть

-- 10. метод ресурса DomainResource
update domains set is_primary = :set_is_primary where id = :key_id and certificate_id = :key_certificate_id returning 1
-- {"key_id":3,"key_certificate_id":1,"set_is_primary":1}

-- d1, InsertOperation → DomainResource::insert()
-- 11. метод ресурса DomainResource
insert into domains (domain_name, is_primary, certificate_id)
values (:domain_name, :is_primary, :certificate_id) returning id
-- {"domain_name":"new.green1.net","is_primary":0,"certificate_id":1} → 53
```

У изменения и удаления колонка связи стоит в `WHERE` — так метод проверяет принадлежность родителю: библиотека за
него этого не делает.

**5. Конец.** Ключи сертификата возвращаются в `WriteRootWriter`. Всего одиннадцать запросов:

| чьи | сколько | какие |
|---|---|---|
| библиотека (только чтение) | 2 | 4 — текущая доставка; 7 — дети владельца связи `domains` |
| методы ресурсов | 9 | 1–3 — `update()` сертификата; 5 — `delete()` доставки; 6 — `insert()` доставки; 8 — `delete()` домена 2; 9–10 — `update()` домена 3; 11 — `insert()` домена |

Число запросов библиотеки от длины списка не зависит. Число запросов методов — дело приложения: помощник примеров
пишет по строке за вызов и ищет строку перед изменением; UseCase приложения может делать это иначе.

### 6.4. База после запроса

| таблица | было | стало |
|---|---|---|
| `certificates` | `nominal 1000` | `nominal 2500` |
| `certificate_details` | `buyer1@example.com`, `Мария Кузнецова` | `new-buyer@example.com`, `NULL` |
| `certificate_delivery_meta` | `EMAIL, is_sent 1` | `SMS, is_sent 0` (новая строка) |
| `domains` | `1`, `2`, `3` | `1` (не тронут), `3` (основной), `53 new.green1.net`; `2` удалён |

---

## 7. Другие ветви поведения

Тот же конвейер, другие данные. SQL — из реальных запусков, с той же пометкой, чей запрос.

### 7.1. Другие списки связи

Список `domains` — всегда полный состав связи; меняется только то, что в нём названо. Корень во всех примерах без
атрибутов, но его `update()` всё равно вызывается: ресурс надо найти и вернуть ключи, по которым привяжутся дети.
Метод сертификата в этом случае выполняет один запрос (`select 1 from certificates where id = :key_id`), ниже он
опущен.

**Только оставленные дети** (сценарий 8 в `example/patch-document.php`):

```json
"domains": {"data": [{"type": "domain", "id": "1"}, {"type": "domain", "id": "3"}]}
```

```
EntityManualReplaceJoinNode (name: "domains", relation: ["id","certificate_id"], resource: DomainResource)
    parent: WriteOperationNode (resource: CertificateWithDetailResource)
        update: ManualUpdateResourceNode (resource: CertificateWithDetailResource)
    child: WriteOperationNode (resource: DomainResource)
        remove: ManualDeleteResourceNode (resource: DomainResource)
```

```sql
-- библиотека
select id from domains where certificate_id = :parent_key order by id for update                  -- → 1, 2, 3
-- метод ресурса DomainResource: delete() домена 2
delete from domains where id = :key_id and certificate_id = :key_certificate_id returning 1       -- {"key_id":2,"key_certificate_id":1}
```

Оба названных домена проверены одним чтением; запросов на каждого оставленного нет.

**Названы все дети** — удалять некого, это видно из прочитанного списка, и `delete()` не вызывается:

```sql
-- библиотека
select id from domains where certificate_id = :parent_key order by id for update                  -- → 1, 2, 3
```

**Пустой список** (сценарий 9) — клиент не оставил ни одного ребёнка. Проверять некого, но детей владельца узел
читает всё равно: удалить их может только метод ресурса, по одному, а для этого нужны их id.

```sql
-- библиотека
select id from domains where certificate_id = :parent_key order by id for update                  -- → 1, 2, 3
-- метод ресурса DomainResource: delete() — три вызова, key_id 1, 2, 3
delete from domains where id = :key_id and certificate_id = :key_certificate_id returning 1
```

То же, когда в списке только новые дети (`lid`): сначала удаления, потом вставки. В том же сценарии 9 `delivery:
null` — узел `EntityManualReplaceNode` без узла связи над ним: чтение текущей доставки (библиотека) и её `delete()`
(метод ресурса), вставки нет.

**Ресурс детей без `DeleteInterface`.** Планировщик ставит `EntityThrowIfUnlistedJoinNode`. Читает детей владельца он
так же, но ничего не удаляет: если клиент назвал не всех, запрос отклоняется —

```json
{"errors": [{"status": "403",
             "title": "Forbidden",
             "detail": "the list replaces components and leaves out store-component that can not be deleted",
             "meta": {"type": "store-component"}}]}
```

Исключение — `Executor\Exception\WriteForbiddenException`. Полный список проходит, и изменяемые дети получают свои
изменения. Отказ приходит при выполнении, а не из парсера: полон ли список, по документу не видно. Сначала
проверяется принадлежность названных (404), потом полнота списка (403). Проверяет это
`test/ReplaceJoin/ReplaceJoinTest.php`.

**Новый владелец.** Если владелец сам только что вставлен (новый ребёнок по `lid` со своими детьми), детей в базе у
него нет: узел связи ничего не читает и не удаляет, а сразу отправляет новых в место детей. Когда новые все
владельцы места (POST), планировщик ставит обычный `WriteJoinNode`.

### 7.2. Что делает метод ресурса

Запись ресурса — только его метод; интерфейс (`Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface`) —
и разрешение, и способ. Что получает метод и что на нём лежит:

| что | как |
|---|---|
| вход | операция как есть: `identity`, `attributes` (`AttributeValues`), `references` (`ReferenceValues`), у владельца — и поддерево детей (`relationships`); колонки связи с родителем `$link` |
| таблицы модели, условие сущности (`getCondition()`) | пишет метод; библиотека о таблицах ресурса при записи не знает |
| значения | метод читает их методами `AttributeValues` (`getString()`, `getInt()`…), которые проверяют тип; отказ — `Resource\Exception\InvalidAttributeException` → 400 с `meta: {type, id \| lid, attribute}` |
| правило над несколькими ресурсами документа | метод владельца видит операцию со всем поддеревом (`hasChildren(name)`) и выполняется раньше записи детей; отказ — `Resource\Exception\InvalidOperationException` → 400 |
| принадлежность родителю | метод ищет строку по id операции **и** колонкам `$link`; чужая строка — «не найдено» |
| «не найдено» | метод изменения или удаления вернул пустые ключи → 404 |
| «не изменилось» против «строки нет» | если строка есть, ключи возвращаются и тогда, когда менять было нечего |
| ключи наверх | первичный ключ и колонки, за которые держатся дети |
| ошибка базы | `PDOException` нарушения ограничения библиотека переводит в ошибку клиента (раздел 8) |

Метод вызывается и тогда, когда у операции нет ни атрибутов, ни ссылок (меняются только связи по владению): ресурс
надо найти и вернуть ключи. Единственное, что делает за ресурс библиотека, — поиск оставленного ребёнка связи «к
одному» (`{id}` без `included`, ветвь `keep`, `KeepEntityWriter`): метод ресурса для него не вызывается.

Дальше — поведение **ресурсов примера**, а не библиотеки: другой ресурс может поступать иначе.

**Значения не изменились.** Прислали те же `nominal` и `buyer_email`, что уже записаны. Помощник примеров значения не
сравнивает: строка найдена — `UPDATE` выполняется:

```sql
-- метод ресурса CertificateWithDetailResource
select 1 from certificates where id = :key_id                                                              -- строка есть: это не 404
update certificates set nominal = :set_nominal where id = :key_id returning 1
update certificate_details set buyer_email = :set_buyer_email where certificate_id = :key_certificate_id returning 1
```

Строка перезаписывается тем же значением (триггеры и версии строк сработают). Приложение, которому это важно,
сравнивает значения в своём методе (`… and nominal is distinct from :nominal`): библиотеке нужны только ключи.

**Строки присоединённой таблицы нет.** Сценарий 2 из `example/patch-document.php`: сертификат без строки в
`certificate_details`. План обоих запросов один — `WriteOperationNode` с ветвью `update` →
`ManualUpdateResourceNode`; что делать с отсутствующей строкой, решает `CertificateWithDetailResource::update()`:

| прислали | что делает метод |
|---|---|
| `recipient_name: null` | `UPDATE` деталей строку не нашёл; все присланные значения `NULL` — вставлять нечего |
| `buyer_email`, `greeting_text` | `UPDATE` деталей строку не нашёл; строка вставляется с присланными значениями |

```sql
-- метод ресурса CertificateWithDetailResource, второй запрос сценария
select 1 from certificates where id = :key_id                                                                    -- {"key_id":21} → строка есть
update certificate_details set buyer_email = :set_buyer_email, greeting_text = :set_greeting_text
where certificate_id = :key_certificate_id returning 1                                                           -- → ни одной строки
insert into certificate_details (buyer_email, greeting_text, certificate_id) values (…) returning certificate_id   -- → 21
```

Колонки главной таблицы не присланы, поэтому её `UPDATE` нет — только поиск сертификата. Если строка деталей есть, а
прислали `NULL`, в колонку пишется `NULL`; строка не удаляется.

**Агрегат одним UseCase.** Когда части объекта связаны правилами (пистолет продаёт то топливо, что лежит в его
резервуаре), создавать их по одной нельзя: отказ последней части оставляет выполненными все предыдущие. Корень
агрегата тогда создаёт всё поддерево сам: его `insert()` получает операцию вместе с детьми, а узлов связей под ним
нет. Это прототип — `example/aggregate-usecase.php`; планировщик так строить не умеет, дерево там собрано
руками. Пример с отдельным UseCase на ресурс — `example/resource-methods.php`.

### 7.3. Чужой ребёнок

Домен 4 принадлежит другому сертификату:

```json
"domains": {"data": [{"type": "domain", "id": "1"}, {"type": "domain", "id": "4"}]}
```

```sql
-- метод ресурса CertificateWithDetailResource: корень без атрибутов, только поиск
select 1 from certificates where id = :key_id
-- {"key_id":1} → строка есть

-- библиотека
select id from domains where certificate_id = :parent_key order by id for update
-- {"parent_key":1} → [{"id":1},{"id":2},{"id":3}]
```

Домена 4 среди детей сертификата 1 нет — узел связи отвечает ошибкой, не вызвав ни одного `delete()`: домены 2 и 3,
которых в списке тоже нет, остаются на месте. Несуществующий домен и чужой для клиента неотличимы. Указателя на
место в документе у операции нет, поэтому ресурс назван типом и `id` в `meta`:

```json
{"errors": [{"status": "404",
             "title": "Resource not found",
             "detail": "domain 4 not found",
             "meta": {"type": "domain", "id": "4"}}]}
```

Исключение — `Executor\Exception\WriteNotFoundException`; документ ошибки собирает вызывающий из его `toError()`.

Здесь до ошибки ничего не изменено: у корня был только поиск. Но если в том же запросе прислать атрибуты сертификата,
его `update()` выполнится раньше, чем дойдёт очередь до доменов (родитель пишется первым), а связи одного владельца
идут по очереди: отказ во второй связи приходит после записи детей первой. Откатить всё это должна транзакция
вызывающего.

У связи «к одному» принадлежность проверяется иначе — ключи пустые, развилка отвечает тем же 404:

- изменение (`{id}` + `included`) — метод `update()` ресурса ребёнка ищет строку по id и `$link`, чужую не находит;
- оставленный ребёнок (`{id}`) — запрос библиотеки (`KeepEntityWriter`) с колонкой связи в `WHERE`:

  ```sql
  -- библиотека: "delivery": {"data": {"type": "delivery", "id": "1"}}
  select certificate_id from certificate_delivery_meta where certificate_id = :key_id and certificate_id = :link_certificate_id
  -- {"key_id":1,"link_certificate_id":1}
  ```

- у ресурса, чей первичный ключ и есть колонка связи (`delivery`), над ветвью стоит сторож `WriteLinkedKeyWriter`:
  `{"type": "delivery", "id": "2"}` у сертификата 1 — 404 (`delivery 2 not found`) без запроса и без вызова метода.

---

## 8. Ответ, транзакция, ошибки

- **Ответ.** Успешный PATCH — `204 No Content` без тела. Свежие данные клиент читает через GET. Ключи корня пример
  печатает только для наглядности.
- **Транзакция.** Дерево её не открывает: атомарность обеспечивает вызывающий. В примере каждый сценарий обёрнут в
  транзакцию, которая откатывается, поэтому база примера не меняется. Транзакция должна охватывать весь вызов, а
  методы ресурсов — писать тем же соединением, которым читает библиотека. Без неё отказ посередине оставляет
  записанным всё, что выполнено до него: в проверке 2026-11-28 отказ второго
  резервуара оставил в базе станцию, адрес и первый резервуар. С общей транзакцией из 146 враждебных запросов (111
  к записи) ни один не изменил базу после отката. Чего транзакция не вернёт — внешние действия методов ресурсов
  (письма, вызовы сервисов): их выполняют после фиксации или в UseCase, который сначала проверяет всё целиком.
- **Ошибки.**

| когда | статус | примеры |
|---|---|---|
| разбор, до первого запроса | 400 | документ не объект (тело `"text"`, `2`, `null`; указатель `""`); неизвестный атрибут или связь; `null` у атрибута без `nullable`; пометка `meta.op` у элемента связи или `meta` не объектом; лишний или дважды использованный ресурс в `included`; значение не принял класс значения атрибута (`class`) |
| разбор | 400 | не прислан обязательный атрибут или связь ресурса для его операции (`required` — маска `AbstractResource::INSERT`/`UPDATE`), либо обязательная связь пуста; указатель — на `attributes`/`relationships` ресурса |
| разбор | 403 | ресурс не реализует интерфейс запрошенной операции (`InsertInterface` / `UpdateInterface` / `DeleteInterface`); `id` у корня POST (клиентские id не поддерживаются) |
| разбор | 409 | `data.type` или `data.id` не совпали с маршрутом |
| разбор | 404 | `PATCH` или `DELETE` с id не в канонической записи (не из цифр, ведущие нули, больше `PHP_INT_MAX`): такого ресурса быть не может (`Parser\Exception\ResourceNotFoundException`) |
| выполнение | 404 | ресурса нет (метод вернул пустые ключи); ребёнок принадлежит другому родителю; родителя из вложенного маршрута нет |
| выполнение | 403 | список связи «один ко многим» не называет ребёнка владельца, а удалять детей этого ресурса нельзя (`Executor\Exception\WriteForbiddenException`) |
| выполнение | 400 | значение не принял метод ресурса `insert()` или `update()` (`InvalidAttributeException`); операцию отклонил метод `insert()`, `update()` или `delete()` (`InvalidOperationException`) |
| выполнение | 404 | запрос метода `insert()` или `update()` сослался на ресурс, которого нет: нарушение внешнего ключа базы (`Executor\Exception\WriteConstraintException`) |
| выполнение | 409 | запрос метода `delete()` (в том числе для детей, которых не назвал список связи) упёрся в строку, которая ещё ссылается на удаляемую, а каскада нет; уникальное значение уже занято другой строкой (то же исключение) |
| выполнение | 400 | колонка `NOT NULL` без значения по умолчанию осталась без значения: клиент не прислал атрибут, не объявленный `required`; значение не прошло `CHECK` таблицы (то же исключение) |
| выполнение | 500 | другая ошибка базы или метода ресурса как есть: значение не того типа (строка в числовой колонке), взаимная блокировка |

Ошибки разбора — `Parser\Exception\InvalidDocumentException` со статусом, они указывают место в документе (`source.pointer`).
Ошибка 404 при выполнении — `Executor\Exception\WriteNotFoundException`, она называет ресурс в `meta` (`{type, id}`), в
том числе родителя из вложенного маршрута: места в документе у неё нет. Так же устроены ошибки 400 при выполнении:
`Executor\Exception\WriteInvalidAttributeException` — значение не принял метод самого ресурса (`insert()` или
`update()` бросил `Resource\Exception\InvalidAttributeException`), в `meta` — `{type, id | lid, attribute}`;
`Executor\Exception\WriteInvalidOperationException` — метод отклонил операцию целиком
(`Resource\Exception\InvalidOperationException`), в `meta` — `{type, id | lid}`.

**Ошибки базы из методов ресурсов.** `INSERT`, `UPDATE` и `DELETE` выполняет код приложения, библиотека этих запросов
не видит. Она видит только `PDOException`, который вышел из метода. Развилка места (`WriteOperationWriter`) ловит
его и, если это нарушение известного ограничения (`WriteConstraintException::of()` — по SQLSTATE PostgreSQL или по
тексту SQLite), превращает в `WriteConstraintException` с типом и именем ресурса операции в `meta`:

| ограничение | метод | статус |
|---|---|---|
| внешний ключ | `insert()`, `update()` | 404 — связанного ресурса нет |
| внешний ключ | `delete()` | 409 — на ресурс ещё ссылаются |
| уникальность | любой | 409 |
| `NOT NULL`, `CHECK` | любой | 400 |

Так же поступает `EntityManualReplaceWriter` с `delete()` текущего ребёнка связи «к одному» (он вызывает метод сам,
мимо развилки). Текст ошибки базы клиенту не уходит — он остаётся в `getPrevious()`. `PDOException`, который не
нарушение ограничения, уходит наверх как есть. Чего перевод не покрывает: отложенные ограничения (срабатывают на
`COMMIT`); приложение, которое само переводит ошибки базы в свои исключения, — их библиотека не узнает; ошибка не
называет атрибут или связь. Собственные запросы библиотеки при записи — чтение, ограничений они не нарушают.

**Что показали враждебные запросы** (2026-11-28). Дыры разбора закрыты:

- id корня PATCH — строка цифр, как у DELETE (иначе 404): раньше он приводился к целому, и `" 1"`, `"1.0"`,
  `"1 OR 1=1"` адресовали ресурс 1;
- кривая пометка элемента to-many (`meta` не объект, `meta.op: null`) — 400: тогда она читалась как «пометки нет»,
  и список становился полной заменой с удалением неназванных детей. С 2026-12-09 пометок нет вовсе: `meta.op` с
  любым значением — 400, иначе документ старого формата с частичным списком был бы прочитан как полный состав.

Второй прогон (фаззеры, по 20 000 испорченных документов на метод) нашёл ещё три, закрыты там же:

- любой id — в канонической записи: строка цифр без ведущих нулей, не больше `PHP_INT_MAX` (id маршрута — 404,
  id в документе — 400). Раньше `"1"` и `"001"` были разными ключами документа для одного ресурса — проверка
  повторов обходилась, ребёнок менялся дважды за запрос;
- число длиннее 64 бит при приведении к целому становилось `PHP_INT_MAX` и адресовало ресурс с этим id — теперь
  это та же проверка канонической записи;
- `lid` — непустая строка везде, где он назван (400): список на его месте давал предупреждение PHP вместо ошибки
  документа.

Что остаётся правилом приложения, а не библиотеки: цель связи по внешнему ключу может принадлежать другому владельцу;
размер документа не проверяется; форму и тип значения атрибута (скаляр, список, объект) парсер не проверяет —
значение уходит в операцию как прислано, и отвечает за него метод ресурса: геттеры `AttributeValues` проверяют тип
(400 при выполнении), а метод, который берёт значение без проверки (`getValue()`, `toArray()`), пишет его в базу на
свой страх. SQL записи целиком принадлежит методам ресурсов — и защита этого SQL (параметры, а не подстановка
значений) тоже.

Что устояло на стороне библиотеки: имена атрибутов, связей и типов сверяются с описанием ресурса; в запросы
библиотеки уходят только идентификаторы, и только параметрами; чужого ребёнка нельзя назвать в списке связи (404),
а изменить или удалить его не даёт метод ресурса, если он, как положено, ищет строку по id и `$link`; первичный
ключ, атрибут только для чтения и колонку связи клиент прислать не может.

---

## 9. Карта классов

Все классы — в `src/` (пространство имён `Ggs\JsonApiEngine\…`); `example/patch-document.php` — только сценарии и
печать деревьев. SQL записи — в ресурсах примера (`example/Resource`) и их помощнике `Example\Database\MainTableWriter`
(не часть библиотеки).

| стадия | где | класс | роль |
|---|---|---|---|
| разбор | `Parser\Update`, `Parser\Insert`, `Parser\Delete`, общее — `Parser\Write` | `UpdateDocumentParser` (PATCH), а также `InsertDocumentParser` (POST) и `DeleteDocumentParser` (DELETE) | у каждого `parse()`; общее ядро — абстрактный `WriteDocumentParser` |
| разбор | `Schema` | `Schema` | схема адреса: ресурс и id из маршрута, связи, доступные по этому адресу; один объект для парсера и планировщика |
| дерево операций | `Parser\Write` | `WriteOperation`: `InsertOperation`, `UpdateOperation`, `KeepOperation`, `DeleteOperation` | операция над одним ресурсом; вид операции — класс |
| дерево операций | `Parser\Write` | `AttributeValues`, `ReferenceValues` | присланные атрибуты (с проверкой типа при чтении) и ссылки по внешнему ключу |
| дерево операций | `Parser\Write` | `RelationshipOperation` | связь по владению: признак замены и операции над детьми |
| дерево операций | `Parser\Write` | `ResourceIdentityInterface`: `PersistentIdentity`, `LocalIdentity` | имя ресурса: `id` или `lid` |
| план | `Plan\Write` | `WritePlanner` | дерево операций → узлы плана |
| план | `Plan\Write` | `WriteRootNode`, `EntityRouteParentNode`, `WriteJoinNode`, `EntityManualReplaceNode`, `WriteOperationNode`, `KeepEntityNode`, `WriteLinkedKeyNode` | корень, родитель вложенного маршрута, связь без проверки состава, замена связи «к одному», развилка по операции, поиск оставленного ребёнка, сторож ветви ресурса с первичным ключом — колонкой связи |
| план | `Plan\Write` | `AbstractEntityReplaceJoinNode`: `EntityManualReplaceJoinNode`, `EntityThrowIfUnlistedJoinNode` | связь «один ко многим» у владельца, который уже есть в базе: список — её полный состав; узел по ресурсу детей (есть `DeleteInterface` или нет) |
| план | `Plan\Insert`, `Plan\Update`, `Plan\Delete` | `ManualInsertResourceNode`, `ManualUpdateResourceNode`, `ManualDeleteResourceNode` | единственные листья записи: ветвь `add`, `update` или `remove` — вызов метода ресурса; таблиц под ними нет |
| план | `Plan\Update`, `Plan\Insert` | `EntityThrowIfNotRelatedNode`, `UpdateReferenceJoinNode`, `InsertReferenceJoinNode` | цель ссылки `OneToOne` через её владельца: изменение (с проверкой связи) и создание вместе с владельцем; в сценариях этого файла не встречаются |
| описание | `Resource` | `InsertInterface`, `UpdateInterface`, `DeleteInterface` | ресурс пишет себя сам: `insert()`, `update()`, `delete()`; интерфейс — и разрешение, и способ |
| описание | `AbstractResource` | `isMethodAllowed()` | можно ли вставлять, изменять, удалять ресурс — по его интерфейсам; проверяет парсер (403) |
| описание | `AbstractResource`, `Resource` | `required` у атрибута (`ResourceAttribute`) и связи (`Relationship`) | маска `AbstractResource::INSERT`/`UPDATE`: что клиент обязан прислать; проверяет парсер |
| сборка | `Executor\Write` | `WriterBuilder` | план → исполнители; объекты ресурсов — из контейнера PSR-11 |
| выполнение | `Executor` | `PushExecutorInterface` | контракт исполнителя: `push(операция, $link)` → ключи |
| выполнение | `Executor\Write` | `WriteRootWriter`, `EntityRouteParentWriter`, `WriteJoinWriter`, `EntityManualReplaceWriter`, `WriteOperationWriter`, `KeepEntityWriter`, `WriteLinkedKeyWriter`, `AbstractEntityReplaceJoinWriter`: `EntityManualReplaceJoinWriter`, `EntityThrowIfUnlistedJoinWriter` | см. таблицу в разделе 5 |
| выполнение | `Executor\Insert`, `Executor\Update`, `Executor\Delete` | `ManualInsertResourceWriter`, `ManualUpdateResourceWriter`, `ManualDeleteResourceWriter`; `InsertReferenceJoinWriter`, `EntityThrowIfNotRelatedWriter`, `UpdateReferenceJoinWriter` | вызов метода ресурса; исполнители узлов цели ссылки |
| выполнение | `Executor\Write` | `StatementRunner` | выполнение запросов самой библиотеки (pg_builder) — только чтение |
| ошибки | `Parser\Exception` | `InvalidDocumentException`, `ResourceNotFoundException` | 400/403/409 разбора с указателем; 404 — id маршрута не в канонической записи |
| ошибки | `Executor\Exception` | `WriteNotFoundException`, `WriteForbiddenException`, `WriteInvalidAttributeException`, `WriteInvalidOperationException`, `WriteConstraintException` | 404 выполнения с ресурсом в `meta`; 403 — неполный список над детьми, которых нельзя удалять; 400 — значение или операцию отклонил метод ресурса; 404/409/400 — `PDOException` метода ресурса: нарушение ограничения базы (внешний ключ, уникальность, `NOT NULL`, `CHECK`) |
| ошибки | `Resource\Exception` | `InvalidAttributeException`, `InvalidOperationException` | отказы, которые бросает метод ресурса; развилка места превращает их в исключения выполнения |

POST и DELETE идут по тому же конвейеру: POST — корни `InsertOperation`, DELETE — корень `DeleteOperation`.
