<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

use Generator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Schema\SchemaLink;
use Ggs\JsonApiEngine\Schema\Schema;

/**
 * Планировщик select: дерево запроса (QueryParser) → дерево узлов плана → шаги преобразования → SQL.
 *
 * Поток: вход — дерево запроса (TreeResource), проверенное парсером → выход — дерево после каждого шага
 * (название шага => корень дерева: nodes, separate, lift, order, close, merge, sql); последнее ('sql') — план, где
 * каждый владелец запроса — EntityScanNode с Select, а каждый ресурс чужого источника — ForeignDataScanNode.
 *
 * Принципы:
 *  1. Иммутабельные узлы + функциональный стиль. Свойства узлов readonly, «изменить» узел — значит
 *     получить новый через with…(). Не тронутые поддеревья переиспользуются как есть, поэтому результат
 *     каждого шага сохраняется и его можно показать (SelectPlanPrinter).
 *  2. Модель итераторов «Вулкан»: у каждого узла фиксированное число входов, и оно видно по классу:
 *       - ResourceNode   — 0 входов, таблица ресурса;
 *       - EntityScanNodeDraft — 1 вход: верх строки (EntitySharedJoinNode или ResourceNode); владелец SQL-запроса;
 *         на шаге sql его заменяет EntityScanNode — тот же вход и собранный запрос;
 *       - ForeignDataScanNode — 1 вход: ResourceNode над чужим источником (Model\ForeignDataSource); SQL у него
 *         нет, читает код источника;
 *       - JoinNode       — 2 входа, outer и inner (EntitySharedJoinNode, PreloadNode,
 *                          HashNestJoinNode, HashJoinNode, MergeNestJoinNode, HashOneJoinNode).
 *  3. Ветка остаётся у своего ресурса. Ветка 1-1 ресурса (logs у delivery) не поднимается над строкой:
 *     её outer — поток самого ресурса внутри строки, поэтому ключ берётся и связь пишется именно ему.
 *     Внутри строки outer нельзя читать наперёд, и 1:N там становится HashJoinNode (хеш по inner).
 *  4. У каждого SQL-запроса ровно один владелец — EntityScanNodeDraft, даже если в запросе один ресурс
 *     (provider, domain, log). ResourceNode — всегда только таблица: порядок потока (order), запрос (select)
 *     и всё, что собирается в SQL, живёт у владельца. Запрос владелец собирает сам из своего поддерева
 *     (EntityScanNodeDraft::withSelect()).
 *  5. Вид источника ресурса решает план, а не сборщик. Ресурс над чужим источником — отдельный лист
 *     ForeignDataScanNode: в общую строку он не входит (шаг separate делает его 1-1 связи HashOneJoinNode),
 *     цепочка предков на нём обрывается (шаг sql), порядок для слияния он даёт только свой (шаг merge).
 *
 * Вызовы своего кода — с именованными аргументами, кроме функций с переменным числом аргументов
 * (sprintf, array_diff): у них аргументы позиционные. Вызовы pg_builder — позиционные, чтобы имена
 * параметров библиотеки не становились частью нашего кода.
 *
 * Маршрут парсер не разбирает — его получает планировщик (`plan()` с `schema`): схема адреса (`Schema\Schema`) —
 * узлы с id от дальнего предка до запрошенного ресурса. Запрошенный узел — тот узел адреса, чей ресурс — корень
 * дерева запроса (`Schema::getNode()`); у него есть id — запрошен один ресурс, нет — коллекция.
 *
 *     GET /certificates/1/domains/2   certificate 1 → domains: domain 2      дерево запроса — domain
 *     GET /certificates/1/domains     certificate 1 → domains: domain        дерево запроса — domain
 *     GET /certificates/1             та же схема                            дерево запроса — certificate
 *     GET /domains/2                  domain 2
 *
 * Правила адреса (id у предков, одна связь по владению между соседями, только сущности) проверяет сама `Schema`;
 * планировщик берёт готовые звенья (`Schema::getLinks()`). Значения лежат в плане, как значения фильтров: план
 * строится на адрес. Со схемой чтение не уходит глубже её узлов (`getTreeInSchema()`): подключить можно только
 * названную связь, а ссылка по внешнему ключу, которой в схеме нет, из ответа убирается. Разрешённые `include` планировщик по схеме не проверяет — это делает
 * `Parser\QuerySchemaChecker` до `QueryParser`.
 *
 * Что делает путь:
 *  - каждый предок — предок корневой строки: его запрос по id приходит в шаг sql начальной цепочкой
 *    (`BuildSqlPass`) и становится CTE запроса корня и всех запросов под ним — дети отбираются по связи без
 *    атрибута родителя у ребёнка, условия предка (условие его сущности, view, RLS) применяются целиком;
 *  - путь к ресурсу (`ofResource()`) — один ресурс: корневому ресурсу добавляется условие по первичному ключу
 *    (фильтр `eq` в его узле — объявлять фильтр по `id` у ресурса не нужно), над планом встаёт
 *    `ThrowIfNotFoundNode` — документ с `data`-объектом, пустой результат — 404 (по этому адресу ничего нет;
 *    запроса проверки нет);
 *  - путь к коллекции (`ofCollection()`) с предками: над планом встаёт `EntityThrowIfRouteNotFoundNode` с запросом
 *    цепочки (строка ближайшего предка со всеми его предками). Пустой список законен, поэтому запрос цепочки
 *    выполняется только при пустом результате: цепочка есть — 200, нет — 404;
 *  - путь к коллекции без предков или пути нет — обычная коллекция, обёрток нет.
 * Обёртка ставится только над результатом последнего шага (`sql`); деревья остальных шагов — без неё.
 *
 * Чего путь не делает: не называет звено, которое не сошлось. Запись описывает маршрут тем же объектом
 * (`Plan\Write\WritePlanner::plan()` с `schema`), но родителя проверяет до первой записи.
 *
 * Ошибки: дерево запроса проверил парсер, поэтому несоответствие здесь — ошибка кода, LogicException.
 *
 * @psalm-import-type TreeResource from QueryParser
 * @psalm-import-type Ancestor from EntityScanNodeDraft
 */
final class SelectPlanner
{
    /**
     * Ключи, обязательные у ресурса в дереве запроса. Проверяются в fromTree(), чтобы несоответствие
     * давало понятное исключение, а не предупреждение PHP и null в узле.
     */
    private const array TREE_RESOURCE_KEYS = ['resource', 'fields', 'filters', 'sort', 'includes'];

    /** Ключи, обязательные у include в дереве запроса */
    private const array TREE_INCLUDE_KEYS = ['type', 'relation', 'resource'];

    /**
     * @param TreeResource $tree   дерево запроса от QueryParser
     * @param Schema|null  $schema схема адреса: запрошенный ресурс — корень дерева — и его предки с их id (см.
     *                             описание класса); null — адреса нет, обычная коллекция
     * @return array<string, ThrowIfNotFoundNode|EntityThrowIfRouteNotFoundNode|ResourceNode|EntityScanNodeDraft|EntityScanNode|ForeignDataScanNode|JoinNode>
     *         название шага => дерево после него ('nodes' — дерево сразу после fromTree()); обёртка маршрута — только
     *         у 'sql'
     * @throws \LogicException если адрес схемы ведёт не к корню дерева или схема нарушает правила адреса
     */
    public function plan(array $tree, ?Schema $schema = null): array
    {
        $resource = $tree['resource'] ?? throw new \LogicException(message: 'Query tree resource is missing keys: resource');
        // Запрошенный узел схемы — узел адреса с ресурсом корня дерева
        $node = $schema?->getNode(resource: $resource);
        $links = $node === null ? [] : $schema->getLinks(node: $node);
        $ancestors = array_map(self::getAncestor(...), $links);
        $id = $node?->id;
        if ($node !== null) {
            // Дерево запроса не уходит глубже схемы: связи — только названные в её узлах
            $tree = self::getTreeInSchema(tree: $tree, node: $node);
        }
        if ($id !== null) {
            // Условие по первичному ключу — обычный фильтр корневого ресурса: объявлять его у ресурса не нужно
            $tree['filters'][] = self::getIdentityFilter(resource: $resource, id: $id);
        }

        // Дерево запроса → узлы; дальше только узлы
        $plan = $this->fromTree(input: $tree);

        // Результат каждого шага сохраняется: узлы иммутабельны, следующий шаг его не испортит
        $result = ['nodes' => $plan];
        foreach ($this->getSteps(ancestors: $ancestors) as $name => $step) {
            $plan = $step(plan: $plan);
            $result[$name] = $plan;
        }

        // Обёртка маршрута — над готовым планом. Путь к ресурсу: один ресурс, проверка цепочки не нужна
        if ($id !== null) {
            if ($plan instanceof ResourceNode || $plan instanceof EntityScanNodeDraft) {
                throw new \LogicException(message: "Single resource {$resource}: the plan did not pass the sql step");
            }
            $plan = new ThrowIfNotFoundNode(
                resource: $resource,
                id: $id,
                input: $plan,
            );
        } elseif ($links !== []) {
            // Коллекция под предками: пустой результат проверяется запросом ближайшего предка с его предками
            if (!$plan instanceof EntityScanNode && !$plan instanceof JoinNode) {
                throw new \LogicException(message: "Address of {$resource}: the plan has no query to restrict");
            }
            $plan = new EntityThrowIfRouteNotFoundNode(
                resource: $links[0]->resource,
                id: $links[0]->id,
                chain: $ancestors[0]['node']->withSelect(ancestors: \array_slice($ancestors, 1)),
                input: $plan,
            );
        }
        $result['sql'] = $plan;

        return $result;
    }

    /**
     * Дерево запроса в границах схемы адреса. Из ресурса схема берёт только описание названной связи; куда идти
     * дальше, решают её узлы — глубже описанного чтение не уходит, хотя ресурс и объявляет связи дальше:
     *  - подключённая связь (`includes`), которой нет в узле схемы, — `LogicException`: клиенту на это отвечает
     *    `Parser\QuerySchemaChecker` (400) до парсера, сюда такое дерево попадает только при забытой сверке. Фильтр
     *    наличия связи требует её подключения, поэтому закрыт этим же правилом;
     *  - связь-ссылка по внешнему ключу, которой нет в узле схемы, убирается из полей ресурса: `QueryParser` кладёт
     *    её в поля по умолчанию, как атрибут, а на этом адресе её нет — идентификатор цели клиент не получает.
     *
     * @param TreeResource $tree
     * @param Schema       $node узел схемы ресурса этого дерева
     * @return TreeResource копия дерева; исходное не меняется
     */
    private static function getTreeInSchema(array $tree, Schema $node): array
    {
        $resource = $node->resource;
        $tree['fields'] = array_values(array_filter(
            $tree['fields'] ?? [],
            static fn(string $name): bool => $resource::getForeignRelationship($name) === null || isset($node->relationships[$name]),
        ));
        foreach ($tree['includes'] ?? [] as $name => $include) {
            $child = $node->relationships[$name] ?? null;
            if ($child === null) {
                throw new \LogicException(
                    message: "Query tree includes {$resource}::{$name}, which is not in the schema of this address: check the query with QuerySchemaChecker",
                );
            }
            $tree['includes'][$name]['resource'] = self::getTreeInSchema(tree: $include['resource'], node: $child);
        }

        return $tree;
    }

    /**
     * Условие «первичный ключ равен id из адреса» в виде фильтра дерева запроса.
     *
     * @param class-string<AbstractResource> $resource
     * @return array{type: 'comparison', attribute: string, operator: string, value: int}
     */
    private static function getIdentityFilter(string $resource, int $id): array
    {
        return ['type' => QueryParser::FILTER_COMPARISON, 'attribute' => $resource::getPrimaryAttribute(), 'operator' => Operator::Eq->value, 'value' => $id];
    }

    /**
     * Предок пути как предок корневой строки: запрос строки предка по id (без полей — в теле CTE и в запросе
     * цепочки нужен только ключ), ключ связи у предка и колонка связи у его ребёнка.
     *
     * @return Ancestor
     */
    private static function getAncestor(SchemaLink $link): array
    {
        $node = new ResourceNode(
            resource: $link->resource,
            filters: [self::getIdentityFilter(resource: $link->resource, id: $link->id)],
        );

        return [
            'node' => new EntityScanNodeDraft(
                input: $node,
            ),
            'resource' => $node,
            'key' => $link->key,
            'column' => $link->column,
        ];
    }

    /**
     * Шаги по порядку: имя шага => PassInterface. Порядок важен — каждый шаг рассчитан на результат предыдущих.
     *
     * @param list<Ancestor> $ancestors предки корня плана: предки пути маршрута, от ближайшего, или пусто
     * @return Generator<string, PassInterface>
     */
    private function getSteps(array $ancestors = []): Generator
    {
        // связь 1-1 с чужим источником выходит из общей строки: EntitySharedJoinNode → HashOneJoinNode
        yield 'separate' => new SeparateForeignDataRule();

        // ветки владельца строки выходят из её outer наверх; ветки 1-1 ресурсов остаются у своего ресурса
        // внутри строки и в EntityScanNodeDraftPass становятся HashJoinNode
        yield 'lift' => new LiftBranchFromOuterRule();

        // PreloadNode под nest join
        yield 'order' => new PreloadBelowNestJoinRule();

        // Владелец EntityScanNodeDraft над каждым запросом, ForeignDataScanNode над ресурсом чужого источника;
        // HashNestJoinNode внутри строки → HashJoinNode
        yield 'close' => new EntityScanNodeDraftPass();

        // Hash → Merge, где обе стороны можно упорядочить по ключу; после close — владельцы строк уже видны
        yield 'merge' => new HashToMergeRule();

        // Select у каждого владельца запроса; ключи соединений у ForeignDataScanNode
        yield 'sql' => new BuildSqlPass(
            ancestors: $ancestors,
        );
    }

    /**
     * Дерево запроса ресурса → узлы плана. Единственное место, где планировщик читает дерево запроса:
     * дальше все шаги работают только с узлами.
     *
     * Ресурс становится ResourceNode с полями, фильтрами и сортировкой из дерева. Каждый include становится
     * соединением класса по виду связи: ONE_TO_ONE — EntitySharedJoinNode (EntitySharedInnerJoinNode, если связь
     * названа фильтром наличия `QueryParser::FILTER_EXISTS` — см. ниже), MANY_TO_ONE — PreloadNode,
     * ONE_TO_MANY — HashNestJoinNode. Include навешиваются в порядке объявления: каждый следующий
     * становится новым корнем, а всё построенное до него — его outer. inner — связанный ресурс,
     * построенный этим же методом рекурсивно.
     *
     * Для сертификата с include provider, detail, delivery, domains получается левая цепочка:
     *   domains( delivery( detail( provider(certificate, provider), detail ), delivery… ), domain… )
     * Порядок из дерева здесь не исправляется: поднять ветки над строкой, закрыть строку и выбрать
     * алгоритм соединения — задачи следующих шагов (lift, order, close, merge).
     *
     * @param array $input узел дерева запроса: resource, fields, filters, sort, includes (имя => описание связи)
     * @return ResourceNode|JoinNode ResourceNode, если у ресурса нет include, иначе соединение последнего include
     * @throws \LogicException если в дереве нет обязательного ключа или вид связи неизвестен
     */
    private function fromTree(array $input): ResourceNode|JoinNode
    {
        // Сначала проверка: без неё отсутствующий ключ дал бы предупреждение PHP и null в узле
        $this->requireKeys(node: $input, keys: self::TREE_RESOURCE_KEYS, where: 'resource');

        // Лист: сам ресурс. Данные из дерева переходят как есть — без нормализации и без ключей связей,
        // их добавит SQL-шаг (см. описание ResourceNode)
        // Фильтры узла по виду записи (`type`): сравнения — условия WHERE ресурса, наличие связи — выбор соединения
        $comparisons = [];
        $required = [];
        foreach ($input['filters'] as $filter) {
            $type = $filter['type'] ?? throw new \LogicException(message: "Query tree filter of {$input['resource']} is missing keys: type");
            if ($type === QueryParser::FILTER_COMPARISON) {
                $comparisons[] = $filter;
                continue;
            }
            if ($type !== QueryParser::FILTER_EXISTS) {
                throw new \LogicException(message: "Unknown filter type '{$type}' of {$input['resource']}");
            }
            $this->requireKeys(node: $filter, keys: ['relationship', 'value'], where: "exists filter of {$input['resource']}");
            if ($filter['value'] !== true) {
                throw new \LogicException(message: "Exists filter '{$filter['relationship']}' of {$input['resource']}: only true is supported");
            }
            if (($input['includes'][$filter['relationship']]['type'] ?? null) !== QueryParser::ONE_TO_ONE) {
                throw new \LogicException(
                    message: "Exists filter '{$filter['relationship']}' of {$input['resource']} needs an included one-to-one relationship",
                );
            }
            $required[$filter['relationship']] = true;
        }

        $node = new ResourceNode(
            resource: $input['resource'],
            fields: $input['fields'],
            filters: $comparisons,
            sort: $input['sort'],
        );

        // $name — имя связи ('delivery'), $include — её описание: type, relation, resource.
        // Перебор в порядке объявления в дереве: от него зависит порядок узлов в исходном плане
        foreach ($input['includes'] as $name => $include) {
            $name = (string) $name;
            // Имя include в тексте исключения — чтобы было видно, какой именно include неполный
            $this->requireKeys(node: $include, keys: self::TREE_INCLUDE_KEYS, where: "include '{$name}'");

            // Класс соединения по виду связи. HashJoinNode и MergeNestJoinNode здесь не создаются:
            // их выбирают EntityScanNodeDraftPass и HashToMergeRule по месту узла в дереве
            // Связь 1-1 обязательна, если её назвал фильтр наличия — у этого ресурса или ниже по пути 1-1: «у машины
            // есть регистрация» отбирает объекты, значит и сама машина обязана быть
            $class = match ($include['type']) {
                QueryParser::ONE_TO_ONE => isset($required[$name]) || self::isRequired(input: $include['resource'])
                    ? EntitySharedInnerJoinNode::class
                    : EntitySharedJoinNode::class,
                QueryParser::MANY_TO_ONE => PreloadNode::class,
                QueryParser::ONE_TO_MANY => HashNestJoinNode::class,
                default => throw new \LogicException(
                    message: "Unknown relationship type '{$include['type']}' in include '{$name}'",
                ),
            };

            // Новый корень: outer — всё, что построено до этого include, inner — связанный ресурс.
            // inner строится рекурсивно, поэтому у связанного ресурса могут быть свои include любой глубины
            $node = new $class(
                name: $name,                        // имя include — имя связи в документе
                relation: $include['relation'],     // [колонка родителя, колонка ребёнка]
                outer: $node,
                inner: $this->fromTree(input: $include['resource']),
            );
        }

        // Корень поддерева ресурса: соединение последнего include или сам ResourceNode, если include нет
        return $node;
    }

    /**
     * Есть ли в узле ресурса или ниже него по связям 1-1 фильтр наличия связи: тогда соединение, которым этот
     * ресурс подключён, тоже обязано быть `JOIN` — иначе строка родителя без него осталась бы в списке.
     *
     * @param array $input узел дерева запроса
     */
    private static function isRequired(array $input): bool
    {
        foreach ($input['filters'] ?? [] as $filter) {
            if (($filter['type'] ?? null) === QueryParser::FILTER_EXISTS) {
                return true;
            }
        }
        foreach ($input['includes'] ?? [] as $include) {
            if (($include['type'] ?? null) === QueryParser::ONE_TO_ONE && self::isRequired(input: $include['resource'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверяет, что в узле дерева запроса есть все обязательные ключи.
     *
     * Проверяется только наличие ключа, а не значение: ключ со значением null или пустым массивом
     * считается присутствующим. Лишние ключи не мешают.
     *
     * Все отсутствующие ключи перечисляются в одном исключении, а не по одному. Например:
     * "Query tree include 'x' is missing keys: relation, resource".
     *
     * @param array    $node  узел дерева запроса: ресурс или include
     * @param string[] $keys  обязательные ключи (TREE_RESOURCE_KEYS или TREE_INCLUDE_KEYS)
     * @param string   $where что проверяется — для текста исключения: 'resource' или "include 'имя'"
     * @throws \LogicException с перечнем отсутствующих ключей
     */
    private function requireKeys(array $node, array $keys, string $where): void
    {
        // Обязательные ключи, которых нет среди ключей узла. array_diff принимает массивы через
        // ...$arrays — аргументы позиционные
        $missing = array_diff($keys, array_keys($node));

        if ($missing !== []) {
            throw new \LogicException(
                message: "Query tree {$where} is missing keys: " . implode(separator: ', ', array: $missing),
            );
        }
    }
}
