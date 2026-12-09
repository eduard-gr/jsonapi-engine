# Как выполняется обновление (PATCH): от документа до SQL

Отчёт описывает запись в `src/` (`Parser\Write`, `Plan\Write`, `Executor\Write` и соседние папки `Insert`, `Update`,
`Delete`) на одном запросе — сценарии 1 из `example/patch-document.php` (`PATCH /certificates/1`). Все деревья, ключи
и SQL ниже взяты из реального запуска:

```bash
php example/patch-document.php     # документ, дерево операций, план, дерево исполнителей, база до и после
```

SQL пример не печатает (журнала запросов в библиотеке нет): запросы ниже сняты с того же сценария отдельным прогоном
на SQLite примера. Блокировку строк (`for update`) SQLite не понимает, её вырезает подключение примера
(`Example\Database\SqlitePdo`); в тексте она показана так, как уходит в PostgreSQL.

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

Запрос проходит четыре стадии. Каждая превращает одно дерево в другое; база трогается только на последней.

```mermaid
flowchart LR
    A["Документ JSON:API<br/>data + included"] -->|"UpdateDocumentParser::parse()"| B["Дерево операций<br/>объекты …Operation"]
    B -->|"WritePlanner::plan()"| C["План<br/>неизменяемые узлы …Node"]
    C -->|"WriterBuilder::getRoot()"| D["Дерево исполнителей<br/>…Writer"]
    D -->|"WriteRootWriter::execute()"| E["SQL в базе<br/>ключи корня"]
```

| стадия | вход | выход | что решает | трогает базу |
|---|---|---|---|---|
| парсер | документ, класс ресурса, id из маршрута | дерево операций | что клиент просит сделать с каждым ресурсом; все ошибки клиента 400/403/409 | нет |
| планировщик | дерево операций | план | какие узлы нужны и в каком порядке; какие таблицы у каждого ресурса | нет |
| сборщик | план, корни, значения из маршрута | дерево исполнителей | ничего: переводит узел плана в исполнитель один к одному | нет |
| выполнение | корень дерева операций | ключи корня | значения: какие строки менять, вставлять, удалять | да |

Три вида деревьев отличаются тем, что в них лежит:

- **дерево операций** — данные запроса: конкретные id, значения атрибутов, операция каждого ресурса (класс
  объекта);
- **план** — только форма: какие ресурсы, связи и таблицы участвуют. Значений и id в нём нет, поэтому один план
  годится для любого запроса той же формы;
- **дерево исполнителей** — план плюс соединение с базой; строится на одно выполнение.

---

## 2. Пример: запрос и база до него

Ресурс точки входа — `CertificateWithDetailResource`: сертификат из двух таблиц
(`LeftJoin(certificates, certificate_details)`), со связями `provider` (внешний ключ), `delivery` (один к одному,
владение) и `domains` (один ко многим, владение).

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

`UpdateDocumentParser::parse(document, route)`, путь — `RoutePath::ofResource()` к сертификату 1.

Документ плоский: все связанные ресурсы лежат в `included`, а в связях — только ссылки. Парсер находит для каждой
ссылки её ресурс и сразу создаёт операцию — объект одного из четырёх классов:

| класс | что значит | данные |
|---|---|---|
| `InsertOperation` | вставить новый ресурс | `lid` (или ничего), атрибуты, связи |
| `UpdateOperation` | изменить существующий | `id`, атрибуты, связи |
| `KeepOperation` | оставить ребёнка, только проверить | `id` |
| `DeleteOperation` | удалить | `id` |

`DeleteOperation` из документа `PATCH` не получается: в нём нет способа назвать ребёнка «на удаление». Удаляемый
ребёнок — тот, которого в списке нет, и находит его не парсер, а выполнение (раздел 6.3, шаг 6).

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

Корень существует, поэтому его операция — `UpdateOperation`. Проверяется, что ресурс можно изменять (`PATCH` в
`AbstractResource::getMethods()`, иначе 403), затем атрибуты и связи.

**Атрибуты.** Каждый должен быть известен, не быть первичным ключом и не быть только для чтения; `null` допустим только
у атрибута с `nullable`. `recipient_name: null` проходит (`nullable`), `buyer_email: null` дал бы 400.

**Связь `delivery`** — один к одному, ключ на стороне сертификата (владение). Операцию даёт форма ссылки:

| ссылка | значение | в примере |
|---|---|---|
| `{type, lid}` + ресурс в `included` | заменить: текущую удалить, новую вставить | да |
| `{type, id}` + ресурс в `included` | изменить текущую | |
| `{type, id}` | оставить, только проверить | |
| `null` | удалить текущую | |

Ссылка `delivery:lid:del1` найдена в индексе и помечена использованной. Замена удаляет текущую доставку, поэтому
проверяется `DELETE` в `getMethods()` у `DeliveryResource`; новый ресурс разбирается рекурсивно в `InsertOperation` (проверяется
`POST`). Связь получает `replace: true`.

**Связь `domains`** — один ко многим, владение. Список такой связи — всегда её полный состав. У владельца, который
уже есть в базе, связь получает `replace: true`: детей, которых в списке нет, быть не должно. По элементам:

| элемент | в `included` | операция | проверка возможности |
|---|---|---|---|
| `{domain, id 1}` | нет | `KeepOperation` | — |
| `{domain, id 3}` | да, `/included/0` | `UpdateOperation` | `PATCH` |
| `{domain, lid d1}` | да, `/included/1` | `InsertOperation` | `POST` |

Все случаи выражаются формой списка:

| что нужно | как прислать |
|---|---|
| оставить ребёнка | назвать `{type, id}` |
| изменить | назвать `{type, id}` и положить ресурс в `included` |
| добавить | назвать `{type, lid}` и положить ресурс в `included` |
| удалить | не называть |
| убрать всех | пустой список |
| не трогать связь | не присылать её |

Пометок операции у элементов нет: `meta.op` в идентификаторе — 400. Можно ли удалять домены (`DELETE` в
`getMethods()`), парсер здесь не проверяет: удалит ли список кого-нибудь, видно только по базе. Это решает
выполнение (раздел 7.1).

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
    attributes: ['nominal' => '2500.00', 'buyer_email' => 'new-buyer@example.com', 'recipient_name' => null],
    references: [],                      // связи по внешнему ключу: имя → PersistentIdentity | null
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
WriteOperationNode (CertificateWithDetailResource)
    update: UpdateResourceNode
```

Ветвей `add` (для `InsertOperation`), `keep` (для `KeepOperation`) и `remove` (для `DeleteOperation`) нет: таких
операций у корня нет. Ветвь `update` исполняет только `UpdateOperation`.

**Шаг 2. Таблицы модели корня.** Ветвь `update` получает дерево таблиц по `getModel()` ресурса
(`LeftJoin(certificates, certificate_details, [id, certificate_id])`):

```
WriteOperationNode (CertificateWithDetailResource)
    update: UpdateResourceNode
        input: UpdateEntityJoinNode (relation: [id, certificate_id])
            main:   UpdateEntityNode (certificates,        key: id,             returning: [id])
            joined: UpdateOptionalEntityNode
                update: UpdateEntityNode (certificate_details, key: certificate_id)
                insert: InsertEntityNode (certificate_details)
```

- `main` — главная таблица. Её строка ищется по `key: id`, значение которого известно сразу: это id ресурса.
- `joined` — присоединённая. Её строка ищется по `key: certificate_id`; значение она получит от `main`, поэтому у `main`
  в `returning` стоит `id`.
- Правая сторона `LeftJoin` необязательна: строки может не быть. Поэтому она обёрнута в `UpdateOptionalEntityNode` с двумя
  входами — изменить строку или, если её нет, вставить.

**Шаг 3. Связь `delivery`.** Связи обходятся в порядке объявления в `getRelationships()` ресурса: `provider`, `delivery`,
`domains`. `provider` — связь по внешнему ключу: её пишет сама строка сертификата, узла у неё нет. `delivery` в документе
есть. Это связь «к одному», и для неё планировщик решает два вопроса по очереди.

*Заменяется ли связь целиком?* Да: у `delivery` стоит `replace: true`. Построенное дерево оборачивается в узел
замены — он удалит текущую доставку:

```
EntityReplaceNode (delivery, relation: [id, certificate_id], child_resource: DeliveryResource)
    input: WriteOperationNode (CertificateWithDetailResource) …       ← всё из шагов 1–2
```

*Есть ли у связи дети?* Да, один. Результат оборачивается в узел связи — он передаст ребёнка дальше:

```
WriteJoinNode (delivery, relation: [id, certificate_id])
    parent: EntityReplaceNode (delivery) …                             ← узел замены над сертификатом
    child:  WriteOperationNode (DeliveryResource)
        add: InsertResourceNode
            input: InsertEntityNode (certificate_delivery_meta)
```

`child` — место детей связи. Операция одна, `InsertOperation`, поэтому ветвь одна. Узел замены стоит внутри `parent`,
поэтому удаление выполнится после записи сертификата, но до вставки новой доставки.

**Шаг 4. Связь `domains`.** Это связь «один ко многим», и её прислал владелец, который уже есть в базе
(`replace: true`). Для такой связи ставится один узел: он и передаёт детей, и приводит состав связи к списку.
Отдельного узла замены под ним нет. Какой именно узел, решает ресурс детей:

| ресурс детей | узел | что будет с ребёнком, которого клиент не назвал |
|---|---|---|
| есть `DELETE`, своего `delete()` нет | `EntityReplaceJoinNode` | удалит запрос узла |
| есть `DELETE` и `DeleteInterface` | `EntityManualReplaceJoinNode` | удалит метод ресурса |
| нет `DELETE` | `EntityThrowIfUnlistedJoinNode` | отказ 403 |

У `DomainResource` есть `DELETE`, своего метода нет — первый случай:

```
EntityReplaceJoinNode (domains, relation: [id, certificate_id], resource: DomainResource)
    parent: WriteJoinNode (delivery) …                                ← всё из шага 3
    child:  WriteOperationNode (DomainResource)
        add:    InsertResourceNode → InsertEntityNode (domains)
        update: UpdateResourceNode → UpdateEntityNode (domains, key: id)
```

`child` — место детей, но только тех, с кем надо что-то сделать: изменяемых и новых. Оставленный домен 1
(`KeepOperation`) в него не уходит, поэтому ветви `keep` нет: его принадлежность проверит сам узел связи. Ветви
`remove` тоже нет: удаляет узел связи. Узел при этом один: будь в списке сто доменов, план был бы тем же.

**Шаг 5. Корень плана.** Сверху ставится `WriteRootNode`. У вложенного маршрута в нём был бы ещё узел проверки
родителя; здесь маршрут не вложенный.

### 4.2. Как меняется форма дерева

В дереве операций связи лежат **внутри** операции. В плане узел связи стоит **над** ресурсом, а связи одного владельца
вытянуты в цепочку слева направо («левый глубокий список»):

```
дерево операций (данные)                  план (форма)

certificate                               WriteRootNode
├── delivery (замена)                     └── EntityReplaceJoinNode domains
│   └── del1                                  ├── parent: WriteJoinNode delivery
└── domains (полный состав)                   │   ├── parent: EntityReplaceNode delivery
    ├── 1                                     │   │   └── input: WriteOperationNode certificate
    ├── 3                                     │   └── child:  WriteOperationNode delivery
    └── d1                                    └── child:  WriteOperationNode domain
```

Зачем цепочка: верхний узел сначала вызывает нижний (`parent`), получает от него ключи владельца и только потом пишет
своих детей. Порядок записи читается снизу вверх: сертификат → удаление прежней доставки → новая доставка → удаление
неназванных доменов → домены из документа. Это порядок объявления связей в
ресурсе, а не порядок в документе.

### 4.3. Итоговый план

```mermaid
flowchart TD
    R["WriteRootNode"] --> JD["EntityReplaceJoinNode<br/>domains"]
    JD -->|parent| JV["WriteJoinNode<br/>delivery"]
    JD -->|child| OD["WriteOperationNode<br/>DomainResource"]
    JV -->|parent| RV["EntityReplaceNode<br/>delivery"]
    RV -->|input| OC["WriteOperationNode<br/>CertificateWithDetailResource"]
    JV -->|child| OV["WriteOperationNode<br/>DeliveryResource"]
    OC -->|update| UC["UpdateResourceNode"]
    UC --> TJ["UpdateEntityJoinNode<br/>id = certificate_id"]
    TJ -->|main| T1["UpdateEntityNode<br/>certificates"]
    TJ -->|joined| T2["UpdateOptionalEntityNode<br/>certificate_details"]
    OV -->|add| IV["InsertResourceNode<br/>certificate_delivery_meta"]
    OD -->|add| ID["InsertResourceNode<br/>domains"]
    OD -->|update| UD["UpdateResourceNode<br/>domains"]
```

### 4.4. Что в план не попадает

План описывает, что в месте **бывает**; для какого элемента — говорят данные.

| остаётся данными | что из этого есть в плане | почему не всё |
|---|---|---|
| операция элемента (класс операции) | ветви `add` / `update` / `keep` / `remove` места | один узел места обслуживает все элементы; ветвь выбирается по элементу |
| признак замены (`RelationshipOperation::$replace`) | вид узла связи | место одно на всех владельцев: через него могут пройти и существующий владелец, и только что вставленный |
| существует ли уже владелец (класс его операции) | ничего | для вставленного владельца узел связи детей в базе не ищет: их там нет |
| id и значения атрибутов | ничего | план не зависит от значений |

Формы связи в плане:

| связь и документ | узлы связи |
|---|---|
| «один ко многим», владелец уже есть в базе | один узел `Entity…JoinNode` (три вида, шаг 4); места детей может не быть |
| «один ко многим», все владельцы места новые (POST, вставленный ребёнок) | только `WriteJoinNode` |
| «к одному»: замена через `lid` | `EntityReplaceNode` под `WriteJoinNode` |
| «к одному»: `{id}` — оставить или изменить | только `WriteJoinNode` |
| «к одному»: `null` | только `EntityReplaceNode` — детей нет, передавать нечего |

Список из одних оставленных детей и пустой список показывают сценарии 8 и 9 в `example/patch-document.php`: в
обоих у узла связи `domains` нет места детей.

У POST ни узла замены, ни узлов `Entity…JoinNode` не бывает (у нового ресурса нечего удалять): в его плане только `WriteJoinNode` и
`WriteOperationNode` с одной ветвью `add`. Поддерево таблиц под `add` строит `InsertPlanner::getEntities()`, под `update` —
`UpdatePlanner::getEntities()`.

---

## 5. Шаг 3. Сборщик: план → дерево исполнителей

`WriterBuilder(pdo, lock, container)->getRoot(plan, statements: [корень])`.

Сборщик ничего не решает: каждый узел плана превращается в исполнитель с тем же именем (`…Node` → `…Writer`) и той же
формой. Добавляется только то, чего в плане нет:

| добавляется | куда |
|---|---|
| соединение с базой (`PDO`) | исполнителям, которые выполняют SQL |
| объект ресурса из контейнера зависимостей | исполнителям, которые вызывают его методы: `deserialize()`, `insert()`, `update()`, `delete()` |
| корни дерева операций | `WriteRootWriter` |
| id родителя из вложенного маршрута | `EntityRouteParentWriter` (здесь нет) |
| флаг `lock` (`FOR KEY SHARE`; в SQLite выключен) | проверке родителя вложенного маршрута |

| узел плана | исполнитель | что делает |
|---|---|---|
| `WriteRootNode` | `WriteRootWriter` | запускает дерево для каждого корня |
| `WriteJoinNode` | `WriteJoinWriter` | владелец, затем его дети с ключом владельца |
| `EntityReplaceJoinNode` | `EntityReplaceJoinWriter` | владелец; `SELECT` его детей с блокировкой; названный не из них — 404; один `DELETE` неназванных; дети из документа |
| `EntityManualReplaceJoinNode` | `EntityManualReplaceJoinWriter` | то же, но на каждого неназванного — операция удаления в место детей: удаляет `delete()` ресурса (раздел 7.5) |
| `EntityThrowIfUnlistedJoinNode` | `EntityThrowIfUnlistedJoinWriter` | то же, но удаления нет: неназванный ребёнок — отказ 403 (раздел 7.1) |
| `EntityReplaceNode` | `EntityReplaceWriter` | связь «к одному»: владелец, затем `DELETE` его текущего ребёнка |
| `WriteOperationNode` | `WriteOperationWriter` | развилка по классу операции |
| `UpdateResourceNode` | `UpdateResourceWriter` | операция → строка «колонка → значение» |
| `UpdateEntityJoinNode` | `UpdateEntityJoinWriter` | главная таблица, затем присоединённая |
| `UpdateOptionalEntityNode` | `UpdateOptionalEntityWriter` | изменить, а если строки нет — вставить |
| `UpdateEntityNode` | `UpdateEntityWriter` | `UPDATE` или `SELECT` одной таблицы |
| `InsertResourceNode` | `InsertResourceWriter` | операция → строка «колонка → значение» |
| `InsertEntityNode` | `InsertEntityWriter` | `INSERT` одной таблицы |
| `KeepEntityNode` | `KeepEntityWriter` | `SELECT` строки главной таблицы: ребёнка связи «к одному» только ищут (`KeepOperation`) |
| `WriteLinkedKeyNode` | `WriteLinkedKeyWriter` | сторож над ветвью `update`/`keep`/`remove`: первичный ключ ресурса — колонка связи, id операции обязан совпасть с ключом родителя |
| `DeleteEntityNode` | `DeleteEntityWriter` | `DELETE` строки главной таблицы |
| `ManualInsertResourceNode`, `ManualUpdateResourceNode`, `ManualDeleteResourceNode` | одноимённые `…Writer` | лист: операция и колонки связи уходят в метод ресурса `insert()`, `update()`, `delete()`, обратно — ключи (раздел 7.5) |
| `EntityManualReplaceNode` | `EntityManualReplaceWriter` | связь «к одному»: владелец, затем `SELECT` его текущего ребёнка и `delete()` ресурса |

Дерево исполнителей примера (форма та же, что у плана):

```
WriteRootWriter (statements: 1)
    root: EntityReplaceJoinWriter (domains, resource: DomainResource)
        parent: WriteJoinWriter (delivery)
            parent: EntityReplaceWriter (delivery, child_resource: DeliveryResource)
                input: WriteOperationWriter (CertificateWithDetailResource)
                    update: UpdateResourceWriter
                        input: UpdateEntityJoinWriter (relation: [id, certificate_id])
                            main:   UpdateEntityWriter (certificates, key: id, returning: [id])
                            joined: UpdateOptionalEntityWriter
                                update: UpdateEntityWriter (certificate_details, key: certificate_id)
                                insert: InsertEntityWriter (certificate_details)
            child: WriteOperationWriter (DeliveryResource)
                add: InsertResourceWriter → InsertEntityWriter (certificate_delivery_meta)
        child: WriteOperationWriter (DomainResource)
            add:    InsertResourceWriter → InsertEntityWriter (domains)
            update: UpdateResourceWriter → UpdateEntityWriter (domains, key: id)
```

---

## 6. Шаг 4. Выполнение: как данные идут по дереву

### 6.1. Правило движения

У каждого исполнителя уровня ресурсов один метод (контракт `Executor\PushExecutorInterface`):

```php
push(WriteOperation $operation, array $link = []): array   // возвращает ключи
```

Исполнители уровня таблиц (`…Entity…Writer`) принимают уже строку «колонка → значение» (контракт
`Executor\EntityWriterInterface`).

- **вниз** идут операция из дерева операций и `$link` — колонки связи от родителя (`[certificate_id => 1]`);
- **вверх** возвращаются ключи записанной строки (`[id => 1, …]`);
- пустые ключи значат «строки нет». На уровне развилки это превращается в 404.

Общего контекста нет: всё, что узлу нужно знать о родителе, приходит в `$link`.

### 6.2. Последовательность вызовов

```mermaid
sequenceDiagram
    participant R as WriteRootWriter
    participant JD as EntityReplaceJoinWriter domains
    participant JV as WriteJoinWriter delivery
    participant RV as EntityReplaceWriter delivery
    participant OC as WriteOperationWriter certificate
    participant OV as WriteOperationWriter delivery
    participant OD as WriteOperationWriter domain
    participant DB as База

    R->>JD: push(сертификат, link пуст)
    JD->>JV: push(сертификат)
    JV->>RV: push(сертификат)
    RV->>OC: push(сертификат)
    Note over OC: UpdateOperation
    OC->>DB: UPDATE certificates
    DB-->>OC: id 1
    OC->>DB: UPDATE certificate_details
    DB-->>OC: certificate_id 1
    OC-->>RV: ключи сертификата, id = 1

    Note over RV: delivery, replace = true
    RV->>DB: DELETE certificate_delivery_meta, certificate_id = 1
    RV-->>JV: ключи сертификата
    JV->>OV: push(del1, link certificate_id = 1)
    Note over OV: InsertOperation
    OV->>DB: INSERT certificate_delivery_meta
    DB-->>OV: 1
    JV-->>JD: ключи сертификата

    Note over JD: domains, владелец уже был в базе
    JD->>DB: SELECT id FROM domains, certificate_id = 1, FOR UPDATE
    DB-->>JD: 1, 2, 3
    Note over JD: названы 1 и 3 — оба свои, не назван 2
    JD->>DB: DELETE domains, certificate_id = 1 и id IN (2)
    Note over JD: домен 1 оставлен — в место детей не уходит
    JD->>OD: push(домен 3, link certificate_id = 1)
    Note over OD: UpdateOperation
    OD->>DB: UPDATE domains, id = 3 и certificate_id = 1
    JD->>OD: push(d1, link certificate_id = 1)
    Note over OD: InsertOperation
    OD->>DB: INSERT domains
    DB-->>OD: 53
    JD-->>R: ключи сертификата
```

### 6.3. Шаг за шагом с SQL

Вызов спускается по цепочке `parent` до самого низа, и запись начинается оттуда.

**1. Сертификат: спуск до развилки.** `WriteRootWriter` → `EntityReplaceJoinWriter(domains)` → `WriteJoinWriter(delivery)` →
`EntityReplaceWriter(delivery)` → `WriteOperationWriter(certificate)`. Узлы связи и замены сначала передают операцию
вниз, ничего не делая. Развилка видит `UpdateOperation` и отдаёт её ветви `update`.

**2. Операция → строка.** `UpdateResourceWriter` превращает операцию в строку «колонка модели → значение» и добавляет
в `$link` первичный ключ (`identity->id`):

```
строка: {nominal: "2500.00", buyer_email: "new-buyer@example.com", recipient_name: null}
link:   {id: 1}
```

В строку попадают только присланные атрибуты. `null` — такое же значение, как остальные: важно присутствие ключа.

**3. Главная таблица.** `UpdateEntityWriter(certificates)` берёт из строки свои колонки (`nominal`) и ищет строку по
`link[id]`:

```sql
update certificates set nominal = :nominal
where id = :key and (nominal is distinct from :nominal) returning id
-- {"nominal":"2500.00","key":1} → [{"id":1}]
```

Условие `is distinct from` не даёт перезаписать строку, если значение то же. Вверх уходят ключи
`{nominal: "2500.00", id: 1}`.

**4. Присоединённая таблица.** `UpdateEntityJoinWriter` берёт из ключей главной `id` и кладёт его в `$link` под именем
колонки присоединённой стороны: `{id: 1, certificate_id: 1}`. `UpdateOptionalEntityWriter` видит в строке колонки
деталей и вызывает изменение:

```sql
update certificate_details set buyer_email = :buyer_email, recipient_name = :recipient_name
where certificate_id = :key
  and (buyer_email is distinct from :buyer_email or recipient_name is distinct from :recipient_name)
returning certificate_id
-- {"buyer_email":"new-buyer@example.com","recipient_name":null,"key":1} → [{"certificate_id":1}]
```

Строка нашлась, вставка не нужна. Ключи обеих таблиц сливаются и уходят вверх — это и есть ключи корня:

```json
{"nominal": "2500.00", "id": 1, "buyer_email": "new-buyer@example.com", "recipient_name": null, "certificate_id": 1}
```

**5. Связь `delivery`.** Ключи вернулись в `EntityReplaceWriter(delivery)`. Он берёт из них ключ владельца (`id = 1`,
колонка `relation[0]`). У связи `replace: true`, поэтому удаляются дети, которых нет в списке. В списке только
новый ребёнок без id, значит удаляются все:

```sql
delete from certificate_delivery_meta where certificate_id = :parent_key
-- {"parent_key":1} → 1 rows
```

Узел замены возвращает ключи сертификата без изменений в `WriteJoinWriter(delivery)`. Тот отправляет ребёнка в
`child` с `link = {certificate_id: 1}` (колонка `relation[1]`). Развилка видит `InsertOperation`:

```sql
insert into certificate_delivery_meta (delivery_channel, is_sent, certificate_id)
values (:delivery_channel, :is_sent, :certificate_id) returning certificate_id
-- {"delivery_channel":"SMS","is_sent":false,"certificate_id":1} → 1
```

Колонка `certificate_id` взята из `$link`: в документе её нет. Узел возвращает вверх ключи сертификата без изменений.

**6. Связь `domains`.** Ключи пришли в `EntityReplaceJoinWriter(domains)`. Он берёт из них ключ владельца (`id = 1`)
и делает три вещи по порядку.

*Читает детей владельца* — один запрос на всю связь, при любой длине списка:

```sql
select id from domains where certificate_id = :parent_key order by id for update
-- {"parent_key":1} → [{"id":1},{"id":2},{"id":3}]
```

Прочитанные строки заблокированы до конца транзакции: другой запрос не изменит и не удалит их, пока идёт запись.

*Сверяет со списком*, без запросов. Названные (дети, которых клиент прислал с `id`) — 1 и 3:

| сравнение | результат | что это значит |
|---|---|---|
| названные, которых нет среди детей владельца | пусто | все названные свои; иначе 404 до любого удаления |
| дети владельца, которых не назвали | 2 | их надо удалить |

*Удаляет неназванных* — одним запросом на всех:

```sql
delete from domains where certificate_id = :parent_key and id in (:unlisted_0)
-- {"parent_key":1,"unlisted_0":2} → 1 rows
```

Затем дети из документа идут в `child` по порядку, каждый с `link = {certificate_id: 1}`. Домен 1 только назван
(`KeepOperation`) — в `child` он не уходит: его принадлежность уже проверена чтением выше, отдельного запроса на
него нет.

```sql
-- домен 3, UpdateOperation
update domains set is_primary = :is_primary
where id = :key and certificate_id = :link_certificate_id and (is_primary is distinct from :is_primary)
returning id
-- {"is_primary":true,"key":3,"link_certificate_id":1} → [{"id":3}]

-- d1, InsertOperation
insert into domains (domain_name, is_primary, certificate_id)
values (:domain_name, :is_primary, :certificate_id) returning id
-- {"domain_name":"new.green1.net","is_primary":false,"certificate_id":1} → 53
```

У изменения колонка связи стоит и в `WHERE`.

**7. Конец.** Ключи сертификата возвращаются в `WriteRootWriter`. Всего восемь запросов.

### 6.4. База после запроса

| таблица | было | стало |
|---|---|---|
| `certificates` | `nominal 1000` | `nominal 2500` |
| `certificate_details` | `buyer1@example.com`, `Мария Кузнецова` | `new-buyer@example.com`, `NULL` |
| `certificate_delivery_meta` | `EMAIL, is_sent 1` | `SMS, is_sent 0` (новая строка) |
| `domains` | `1`, `2`, `3` | `1` (не тронут), `3` (основной), `53 new.green1.net`; `2` удалён |

---

## 7. Другие ветви поведения

Тот же конвейер, другие данные. SQL — из реальных запусков.

### 7.1. Другие списки связи

Список `domains` — всегда полный состав связи; меняется только то, что в нём названо. Корень во всех примерах без
атрибутов, поэтому первый запрос — поиск сертификата (`select id from certificates where id = :key`), ниже он
опущен.

**Только оставленные дети** (сценарий 8 в `example/patch-document.php`):

```json
"domains": {"data": [{"type": "domain", "id": "1"}, {"type": "domain", "id": "3"}]}
```

```
EntityReplaceJoinNode (domains)
    parent: WriteOperationNode (CertificateWithDetailResource)
    child:  нет — отправлять в место детей нечего
```

```sql
select id from domains where certificate_id = :parent_key order by id for update   -- → 1, 2, 3
delete from domains where certificate_id = :parent_key and id in (:unlisted_0)     -- {"unlisted_0":2} → 1 rows
```

Оба названных домена проверены одним чтением; запросов на каждого оставленного нет.

**Названы все дети** — удалять некого, это видно из прочитанного списка, и `DELETE` не выполняется:

```sql
select id from domains where certificate_id = :parent_key order by id for update   -- → 1, 2, 3
```

**Пустой список** (сценарий 9) — клиент не оставил ни одного ребёнка. Проверять некого, поэтому детей владельца
узел не читает:

```sql
delete from domains where certificate_id = :parent_key                              -- {"parent_key":1} → 3 rows
```

То же, когда в списке только новые дети (`lid`): сначала этот `DELETE`, потом вставки.

**Ресурс детей без `DELETE`.** Планировщик ставит `EntityThrowIfUnlistedJoinNode`. Читает детей владельца он так же,
но ничего не удаляет: если клиент назвал не всех, запрос отклоняется —

```json
{"errors": [{"status": "403",
             "title": "Forbidden",
             "detail": "the list replaces components and leaves out store-component that can not be deleted",
             "meta": {"type": "store-component"}}]}
```

Исключение — `Executor\Exception\WriteForbiddenException`. Полный список проходит, и изменяемые дети получают свои
изменения. Отказ приходит при выполнении, а не из парсера: полон ли список, по документу не видно. Проверяет это
`test/ReplaceJoin/ReplaceJoinTest.php`.

**Новый владелец.** Если владелец сам только что вставлен (новый ребёнок по `lid` со своими детьми), детей в базе у
него нет: узел связи ничего не читает и не удаляет, а сразу вставляет новых. Когда новые все владельцы места (POST),
планировщик ставит обычный `WriteJoinNode`.

### 7.2. Значения не изменились

Прислали те же `nominal` и `buyer_email`, что уже записаны:

```sql
update certificates set nominal = :nominal where id = :key and (nominal is distinct from :nominal) returning id
-- → []                                   строка не тронута
select id from certificates where id = :key
-- → [{"id":1}]                           но она есть: это не 404
```

`UPDATE` без результата не отличает «нечего менять» от «строки нет», поэтому следом идёт `SELECT`. То же повторяется
для `certificate_details`. Триггеры и версии строк зря не срабатывают.

### 7.3. Строки присоединённой таблицы нет

Сценарий 2 из `example/patch-document.php`: сертификат без строки в `certificate_details`.

| прислали | что происходит |
|---|---|
| `recipient_name: null` | `UPDATE` и `SELECT` строку не нашли; все присланные значения `NULL` — вставлять нечего |
| `buyer_email`, `greeting_text` | `UPDATE` и `SELECT` строку не нашли; строка вставляется |

```sql
select id from certificates where id = :key                                                                                                            -- → [{"id":21}]
update certificate_details set buyer_email = :buyer_email, greeting_text = :greeting_text where certificate_id = :key and (…) returning certificate_id   -- → []
select certificate_id from certificate_details where certificate_id = :key                                                                             -- → []
insert into certificate_details (buyer_email, greeting_text, certificate_id) values (…) returning certificate_id                                       -- → 21
```

Первый запрос — поиск корня: колонки главной таблицы не присланы, поэтому вместо `UPDATE` идёт `SELECT` (нужны ключ
для присоединённой таблицы и сам факт, что сертификат есть). Остальное — работа `UpdateOptionalEntityWriter`: изменить,
а если строки нет — вставить. Если строка есть, а прислали `NULL`,
в колонку пишется `NULL`; строка не удаляется.

### 7.4. Чужой ребёнок

Домен 4 принадлежит другому сертификату:

```json
"domains": {"data": [{"type": "domain", "id": "1"}, {"type": "domain", "id": "4"}]}
```

```sql
select id from certificates where id = :key
-- {"key":1} → [{"id":1}]                 корень: атрибутов нет, только поиск
select id from domains where certificate_id = :parent_key order by id for update
-- {"parent_key":1} → [{"id":1},{"id":2},{"id":3}]
```

Домена 4 среди детей сертификата 1 нет — узел связи отвечает ошибкой, не выполнив ни одного удаления: домены 2 и 3,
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
его `UPDATE` выполнятся раньше, чем дойдёт очередь до доменов (родитель пишется первым), а связи одного владельца
идут по очереди: отказ во второй связи приходит после записи детей первой. Откатить всё это должна транзакция
вызывающего.

У связи «к одному» принадлежность проверяется иначе: колонка связи стоит в `WHERE` изменения или поиска ребёнка,
чужой ребёнок не находится, ключи пустые, развилка отвечает тем же 404.

### 7.5. Ресурс пишет себя сам

Ресурс может заменить запись движка своим методом, который вызывает код приложения (UseCase). Признак — интерфейс
ресурса: `Resource\InsertInterface` (`insert()`), `Resource\UpdateInterface` (`update()`),
`Resource\DeleteInterface` (`delete()`). Разрешения это не даёт: бит в `getMethods()` нужен по-прежнему.

Разбор не меняется. Меняется план: планировщик смотрит на класс ресурса и в ветвь места ставит лист вместо узла
движка. Под листом нет ни строки, ни таблиц:

```
движок                                          метод ресурса
WriteOperationNode (DomainResource)             WriteOperationNode (DomainResource)
    add:    InsertResourceNode                      add:    ManualInsertResourceNode
                input: InsertEntityNode (domains)
    update: UpdateResourceNode                      update: ManualUpdateResourceNode
                input: UpdateEntityNode (domains)
    remove: DeleteEntityNode                        remove: ManualDeleteResourceNode
```

| что | движок | метод ресурса |
|---|---|---|
| вход | строка «колонка → значение» из операции | операция как есть (`attributes`, `references`, у корня агрегата — и дети) и колонки связи `$link` |
| таблицы модели, условие сущности | пишет движок | пишет метод |
| принадлежность родителю | условие в `WHERE` | метод ищет строку по id и `$link` |
| «не найдено» | запрос не вернул строку | метод вернул пустые ключи → 404 |
| отказ в значении | — | `Resource\Exception\InvalidAttributeException` → 400 с `meta: {type, id \| lid, attribute}` |
| ключи наверх | из `RETURNING` | из ответа метода: первичный ключ и колонки, за которые держатся дети |

Каждый интерфейс заменяет только свою ветвь; поиск (`keep`) всегда выполняет движок. Узлы связей над местом те же:
детям нужны только ключи владельца. Сторож `WriteLinkedKeyNode` ставится и над такой ветвью.

**Неназванные дети.** Одним `DELETE` удалять детей, которые удаляют себя сами, нельзя: метод остался бы в стороне.
Для связи «один ко многим» на ресурс с `DeleteInterface` планировщик ставит `EntityManualReplaceJoinNode`. Его
исполнитель читает детей владельца тем же запросом, сверяет список, а на каждого неназванного создаёт операцию
удаления и отправляет её в место детей — в ветвь `remove`, где стоит обычный `ManualDeleteResourceWriter`:

```
select id from domains where certificate_id = :parent_key order by id for update
→ на каждого неназванного: место детей → DomainResource::delete(DeleteOperation(id), [certificate_id => ключ владельца])
```

Поэтому место детей у этого узла есть всегда, даже при пустом списке, и всегда с ветвью `remove`. Пустые ключи от
метода — ошибка 404, как при любом удалении: эту строку узел только что прочитал и заблокировал. Мимо метода ресурс
удаляется только потомком удаляемого владельца — каскадом базы.

**Агрегат одним UseCase.** Когда части объекта связаны правилами (пистолет продаёт то топливо, что лежит в его
резервуаре), создавать их по одной нельзя: отказ последней части оставляет выполненными все предыдущие. Корень
агрегата тогда создаёт всё поддерево сам: его `insert()` получает операцию вместе с детьми, а узлов связей под ним
нет. Это прототип — `example/aggregate-usecase.php`; планировщик так строить ещё не умеет, дерево там собрано
руками. Пример с отдельным UseCase на ресурс — `example/resource-methods.php`.

---

## 8. Ответ, транзакция, ошибки

- **Ответ.** Успешный PATCH — `204 No Content` без тела. Свежие данные клиент читает через GET. Ключи корня пример
  печатает только для наглядности.
- **Транзакция.** Дерево её не открывает: атомарность обеспечивает вызывающий. В примере каждый сценарий обёрнут в
  транзакцию, которая откатывается, поэтому база примера не меняется. Транзакция должна охватывать весь вызов. Без
  неё отказ посередине оставляет записанным всё, что выполнено до него: в проверке 2026-11-28 отказ второго
  резервуара оставил в базе станцию, адрес и первый резервуар. С общей транзакцией из 146 враждебных запросов (111
  к записи) ни один не изменил базу после отката. Чего транзакция не вернёт — внешние действия методов ресурсов
  (письма, вызовы сервисов): их выполняют после фиксации или в UseCase, который сначала проверяет всё целиком.
- **Ошибки.**

| когда | статус | примеры |
|---|---|---|
| разбор, до первого запроса | 400 | документ не объект (тело `"text"`, `2`, `null`; указатель `""`); неизвестный атрибут или связь; `null` у атрибута без `nullable`; значение атрибута — список или объект; пометка `meta.op` у элемента связи или `meta` не объектом; лишний или дважды использованный ресурс в `included` |
| разбор | 400 | не прислан обязательный атрибут или связь ресурса для его операции (`required` — маска `AbstractResource::INSERT`/`UPDATE`), либо обязательная связь пуста; указатель — на `attributes`/`relationships` ресурса |
| разбор | 403 | в `getMethods()` ресурса нет метода (`INSERT` / `UPDATE` / `DELETE`) для запрошенной операции; `id` у корня POST (клиентские id не поддерживаются) |
| разбор | 409 | `data.type` или `data.id` не совпали с маршрутом |
| разбор | 404 | `PATCH` или `DELETE` с id не в канонической записи (не из цифр, ведущие нули, больше `PHP_INT_MAX`): такого ресурса быть не может (`Parser\Exception\ResourceNotFoundException`) |
| выполнение | 404 | ресурса нет; ребёнок принадлежит другому родителю; родителя из вложенного маршрута нет |
| выполнение | 403 | список связи «один ко многим» не называет ребёнка владельца, а удалять детей этого ресурса нельзя (`Executor\Exception\WriteForbiddenException`) |
| выполнение | 400 | значение не принял метод ресурса: `deserialize()`, `insert()` или `update()` (отказ UseCase) |
| выполнение | 404 | вставка или изменение ссылаются на ресурс, которого нет: нарушение внешнего ключа базы (`Executor\Exception\WriteConstraintException`) |
| выполнение | 409 | удаление (в том числе детей, которых не назвал список связи) упёрлось в строку, которая ещё ссылается на удаляемую, а каскада нет; уникальное значение уже занято другой строкой (то же исключение) |
| выполнение | 400 | колонка `NOT NULL` без значения по умолчанию осталась без значения: клиент не прислал атрибут, не объявленный `required` (то же исключение) |
| выполнение | 500 | другая ошибка базы как есть: `CHECK`, значение не того типа (строка в числовой колонке) |

Ошибки разбора — `Parser\Exception\InvalidDocumentException` со статусом, они указывают место в документе (`source.pointer`).
Ошибка 404 при выполнении — `Executor\Exception\WriteNotFoundException`, она называет ресурс в `meta` (`{type, id}`), в
том числе родителя из вложенного маршрута: места в документе у неё нет. Так же устроена ошибка 400 при выполнении —
`Executor\Exception\WriteInvalidAttributeException`: значение не принял метод самого ресурса — `deserialize()`
(`Resource\DeserializeInterface`), `insert()` или `update()` (`Resource\InsertInterface`, `UpdateInterface`), в `meta` —
`{type, id | lid, attribute}`.

**Что показали враждебные запросы** (2026-11-28). Три дыры разбора закрыты:

- id корня PATCH — строка цифр, как у DELETE (иначе 404): раньше он приводился к целому, и `" 1"`, `"1.0"`,
  `"1 OR 1=1"` адресовали ресурс 1;
- кривая пометка элемента to-many (`meta` не объект, `meta.op: null`) — 400: тогда она читалась как «пометки нет»,
  и список становился полной заменой с удалением неназванных детей. С 2026-12-09 пометок нет вовсе: `meta.op` с
  любым значением — 400, иначе документ старого формата с частичным списком был бы прочитан как полный состав;
- значение атрибута не скаляр (список, объект) — 400, если его пишет движок: раньше оно доходило до базы строкой
  `Array`. Составное значение принимает только ресурс со своим кодом (`DeserializeInterface`, `InsertInterface`,
  `UpdateInterface`).

Второй прогон (фаззеры, по 20 000 испорченных документов на метод) нашёл ещё три, закрыты там же:

- любой id — в канонической записи: строка цифр без ведущих нулей, не больше `PHP_INT_MAX` (id маршрута — 404,
  id в документе — 400). Раньше `"1"` и `"001"` были разными ключами документа для одного ресурса — проверка
  повторов обходилась, ребёнок менялся дважды за запрос;
- число длиннее 64 бит при приведении к целому становилось `PHP_INT_MAX` и адресовало ресурс с этим id — теперь
  это та же проверка канонической записи;
- `lid` — непустая строка везде, где он назван (400): список на его месте давал предупреждение PHP вместо ошибки
  документа.

Что остаётся правилом приложения, а не движка: цель связи по внешнему ключу может принадлежать другому владельцу;
типы скалярных значений и размер документа не проверяются.

Что устояло: имена атрибутов, связей, типов и операторов сверяются с описанием ресурса и в SQL из запроса не
попадают; значения уходят параметрами; чужого ребёнка нельзя изменить, удалить или назвать в списке связи ни
через документ, ни через вложенный маршрут (404); первичный ключ, атрибут только для чтения и колонку связи клиент
записать не может.

---

## 9. Карта классов

Все классы — в `src/` (пространство имён `Ggs\JsonApiEngine\…`); `example/patch-document.php` — только сценарии и
печать деревьев.

| стадия | где | класс | роль |
|---|---|---|---|
| разбор | `Parser\Update`, `Parser\Insert`, `Parser\Delete`, общее — `Parser\Write` | `UpdateDocumentParser` (PATCH), а также `InsertDocumentParser` (POST) и `DeleteDocumentParser` (DELETE) | у каждого `parse()`; общее ядро — абстрактный `WriteDocumentParser` |
| дерево операций | `Parser\Write` | `WriteOperation`: `InsertOperation`, `UpdateOperation`, `KeepOperation`, `DeleteOperation` | операция над одним ресурсом; вид операции — класс |
| дерево операций | `Parser\Write` | `RelationshipOperation` | связь по владению: признак замены и операции над детьми |
| дерево операций | `Parser\Write` | `ResourceIdentityInterface`: `PersistentIdentity`, `LocalIdentity` | имя ресурса: `id` или `lid` |
| план | `Plan\Write` | `WritePlanner` | дерево операций → узлы плана |
| план | `Plan\Write` | `WriteRootNode`, `EntityRouteParentNode`, `WriteJoinNode`, `EntityReplaceNode`, `WriteOperationNode`, `KeepEntityNode`, `WriteLinkedKeyNode` | корень, родитель вложенного маршрута, связь без проверки состава, замена связи «к одному», развилка по операции, поиск ресурса без изменения, сторож ветви ресурса с первичным ключом — колонкой связи |
| план | `Plan\Write` | `AbstractEntityReplaceJoinNode`: `EntityReplaceJoinNode`, `EntityManualReplaceJoinNode`, `EntityThrowIfUnlistedJoinNode` | связь «один ко многим» у владельца, который уже есть в базе: список — её полный состав; узел по ресурсу детей |
| план | `Plan\Insert` | `InsertPlanner`, `InsertResourceNode`, `InsertEntityJoinNode`, `InsertOptionalEntityNode`, `InsertEntityNode` | вставка ресурса и его таблиц; `getEntities()` — дерево таблиц по `getModel()` |
| план | `Plan\Insert`, `Update`, `Delete` | `ManualInsertResourceNode`, `ManualUpdateResourceNode`, `ManualDeleteResourceNode` | запись методом ресурса (`Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface`): лист в ветви `add`, `update` или `remove` вместо узла движка, таблиц под ним нет; неназванных детей связи на ресурс с `DeleteInterface` удаляет метод ресурса по одному (`EntityManualReplaceJoinNode`; у связи «к одному» — `EntityManualReplaceNode`) |
| план | `Plan\Update` | `UpdatePlanner`, `UpdateResourceNode`, `UpdateEntityJoinNode`, `UpdateOptionalEntityNode`, `UpdateEntityNode` | изменение ресурса и его таблиц; `getEntities()` — дерево таблиц по `getModel()` |
| план | `Plan\Delete` | `DeleteEntityNode` | удаление ресурса |
| описание | `AbstractResource` | `InsertInterface`, `UpdateInterface`, `DeleteInterface` | ресурс пишет себя сам: метод вместо записи движка (раздел 7.5) |
| описание | `AbstractResource` | `required` у атрибута и связи | маска `INSERT`/`UPDATE`: что клиент обязан прислать; проверяет парсер |
| сборка | `Executor\Write` | `WriterBuilder` | план → исполнители |
| выполнение | `Executor` | `PushExecutorInterface`, `EntityWriterInterface` | контракты уровня ресурсов и уровня таблиц |
| выполнение | `Executor\Write`, `Insert`, `Update`, `Delete` | одноимённые `…Writer` | см. таблицу в разделе 5 |
| выполнение | `Executor\Write` | `ResourceDeserializer`, `StatementRunner` | строка ресурса из данных операции; выполнение запроса pg_builder |
| ошибки | `Parser`, `Executor\Write` | `InvalidDocumentException`, `WriteNotFoundException`, `WriteForbiddenException`, `WriteInvalidAttributeException`, `WriteConstraintException` | 400/403/409 разбора с указателем; 404 выполнения с ресурсом в `meta`; 403 выполнения — неполный список над детьми без `DELETE`; 400 выполнения — отказ метода ресурса; 404/409/400 выполнения — нарушение ограничения базы (внешний ключ, уникальность, `NOT NULL`) |
| методы записи | `AbstractResource` | `getMethods()` (`INSERT`, `UPDATE`, `DELETE`), `isMethodAllowed()` | битовая маска на классе ресурса, проверяет парсер |

POST и DELETE идут по тому же конвейеру: POST — корни `InsertOperation`, DELETE — корень `DeleteOperation`.
