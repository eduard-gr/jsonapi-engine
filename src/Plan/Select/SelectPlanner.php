<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

use Generator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Resource\OneToMany;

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
 * Маршрут парсер не разбирает — его получает планировщик (`plan()` с `path`). Путь — ресурсы от дальнего предка до
 * ресурса точки входа (корня дерева), каждое звено называет свой аргумент: имя параметра адреса, значение — id
 * ресурса звена.
 *
 *     GET /certificates/1/domains/2   path: [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id']
 *     GET /certificates/1/domains     path: [CertificateResource::class => 'certificate_id', DomainResource::class => null]
 *     GET /domains/2                  path: [DomainResource::class => 'domain_id']
 *
 * Значений в плане нет — только имена: условие по id ресурса звена — фильтр `eq` со значением
 * `RouteArgument` (объявлять фильтр по `id` у ресурса не нужно), значения даёт сборщик при каждом выполнении
 * (`ReaderBuilder::build()`/`execute()` с `arguments`). Поэтому план не зависит от значений адреса: один план на
 * маршрут. Имя аргумента задаёт маршрут, с именами колонок оно не связано.
 *
 * Что делает путь:
 *  - каждый предок — предок корневой строки: его запрос по id приходит в шаг sql начальной цепочкой
 *    (`BuildSqlPass`) и становится CTE запроса корня и всех запросов под ним — дети отбираются по связи без
 *    атрибута родителя у ребёнка, условия предка (его постоянные колонки, view, RLS) применяются целиком. Связь
 *    соседних ресурсов пути ищется по классам: единственная `OneToMany` родителя на ребёнка; обе стороны — сущности;
 *  - у последнего звена есть аргумент — строгий путь, один ресурс: корневому ресурсу добавляется условие по
 *    первичному ключу, над планом встаёт `ThrowIfNotFoundNode` — документ с `data`-объектом, пустой результат —
 *    404 (по этому адресу ничего нет; запроса проверки нет);
 *  - у последнего звена аргумента нет (`null`), а предки есть — коллекция под предками: над планом встаёт
 *    `EntityThrowIfRouteNotFoundNode` с запросом цепочки (строка ближайшего предка со всеми его предками). Пустой
 *    список законен, поэтому запрос цепочки выполняется только при пустом результате: цепочка есть — 200, нет —
 *    404;
 *  - путь пуст или в нём один ресурс без аргумента — обычная коллекция, обёрток нет.
 * Обёртка ставится только над результатом последнего шага (`sql`); деревья остальных шагов — без неё.
 *
 * Чего путь не делает: не называет звено, которое не сошлось; ресурс не может встретиться в пути дважды (класс —
 * ключ массива). Запись описывает маршрут тем же путём (`Plan\Write\WritePlanner::plan()` с `path`), но родителя
 * проверяет до первой записи.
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
     * @param TreeResource                                   $tree дерево запроса от QueryParser
     * @param array<class-string<AbstractResource>, ?string> $path путь маршрута: ресурс → имя его аргумента, от
     *                                                             дальнего предка до корня дерева; у предка имя
     *                                                             обязательно, у корня null — коллекция (см. описание
     *                                                             класса). Пусто — маршрута нет
     * @return array<string, ThrowIfNotFoundNode|EntityThrowIfRouteNotFoundNode|ResourceNode|EntityScanNodeDraft|EntityScanNode|ForeignDataScanNode|JoinNode>
     *         название шага => дерево после него ('nodes' — дерево сразу после fromTree()); обёртка маршрута — только
     *         у 'sql'
     * @throws \LogicException если путь не кончается корнем дерева, предок не назвал аргумент, имена аргументов
     *                         повторяются, соседние ресурсы пути не связаны единственной `OneToMany` или одна из
     *                         сторон звена — чужой источник
     */
    public function plan(array $tree, array $path = []): array
    {
        $resource = $tree['resource'] ?? throw new \LogicException(message: 'Query tree resource is missing keys: resource');
        $ancestors = self::getRouteAncestors(path: $path, resource: $resource);
        $argument = $path[$resource] ?? null;
        if ($argument !== null) {
            // Условие по первичному ключу — обычный фильтр корневого ресурса: объявлять его у ресурса не нужно
            $tree['filters'][] = self::getIdentityFilter(resource: $resource, argument: $argument);
        }

        // Дерево запроса → узлы; дальше только узлы
        $plan = $this->fromTree(input: $tree);

        // Результат каждого шага сохраняется: узлы иммутабельны, следующий шаг его не испортит
        $result = ['nodes' => $plan];
        foreach ($this->getSteps(ancestors: $ancestors) as $name => $step) {
            $plan = $step(plan: $plan);
            $result[$name] = $plan;
        }

        // Обёртка маршрута — над готовым планом. Строгий путь: один ресурс, проверка цепочки не нужна
        if ($argument !== null) {
            if ($plan instanceof ResourceNode || $plan instanceof EntityScanNodeDraft) {
                throw new \LogicException(message: "Single resource {$resource}: the plan did not pass the sql step");
            }
            $plan = new ThrowIfNotFoundNode(
                resource: $resource,
                argument: $argument,
                input: $plan,
            );
        } elseif ($ancestors !== []) {
            // Коллекция под предками: пустой результат проверяется запросом ближайшего предка с его предками
            if (!$plan instanceof EntityScanNode && !$plan instanceof JoinNode) {
                throw new \LogicException(message: "Route path to {$resource}: the plan has no query to restrict");
            }
            $nearest = $ancestors[0];
            $plan = new EntityThrowIfRouteNotFoundNode(
                resource: $nearest['resource']->resource,
                argument: (string) $path[$nearest['resource']->resource],
                chain: $nearest['node']->withSelect(ancestors: \array_slice($ancestors, 1)),
                input: $plan,
            );
        }
        $result['sql'] = $plan;

        return $result;
    }

    /**
     * Условие «первичный ключ равен аргументу маршрута» в виде фильтра дерева запроса: значения ещё нет, на его
     * месте — `RouteArgument`.
     *
     * @param class-string<AbstractResource> $resource
     * @return array{attribute: string, operator: string, value: RouteArgument}
     */
    private static function getIdentityFilter(string $resource, string $argument): array
    {
        return [
            'attribute' => $resource::getPrimaryAttribute(),
            'operator' => Operator::Eq->value,
            'value' => new RouteArgument(
                name: $argument,
            ),
        ];
    }

    /**
     * Предки пути как цепочка предков корневой строки, от ближайшего: запрос строки предка по id (без полей — в теле
     * CTE и в запросе цепочки нужен только ключ), ключ связи у предка и колонка связи у его ребёнка.
     *
     * @param array<class-string<AbstractResource>, ?string> $path
     * @param class-string<AbstractResource>                 $resource корневой ресурс дерева
     * @return list<Ancestor>
     * @throws \LogicException см. plan()
     */
    private static function getRouteAncestors(array $path, string $resource): array
    {
        if ($path === []) {
            return [];
        }
        $resources = array_keys($path);
        if ($resources[\count($resources) - 1] !== $resource) {
            throw new \LogicException(message: "Route path must end with the resource of the query tree: {$resource}");
        }
        $names = array_filter($path, static fn(?string $argument): bool => $argument !== null);
        if (\count(array_unique($names)) !== \count($names)) {
            throw new \LogicException(message: 'Route path: argument names must be unique');
        }

        $ancestors = [];
        foreach (\array_slice($resources, 0, -1) as $position => $parent) {
            $child = $resources[$position + 1];
            $argument = $path[$parent]
                ?? throw new \LogicException(message: "Route path: {$parent} needs an argument name");
            if (ModelTree::of($parent)->isForeignData() || ModelTree::of($child)->isForeignData()) {
                throw new \LogicException(
                    message: "Route path {$parent} → {$child}: an ancestor is a condition in SQL, with a foreign data "
                        . 'source the route arguments go to the source as is — plan without the path',
                );
            }
            $relation = self::getRouteRelation(parent: $parent, child: $child);
            $node = new ResourceNode(
                resource: $parent,
                filters: [self::getIdentityFilter(resource: $parent, argument: $argument)],
            );
            // Цепочка — от ближайшего: каждый следующий предок встаёт перед уже собранными
            array_unshift($ancestors, [
                'node' => new EntityScanNodeDraft(
                    input: $node,
                ),
                'resource' => $node,
                'key' => $relation[0],
                'column' => $relation[1],
            ]);
        }

        return $ancestors;
    }

    /**
     * Колонки связи соседних ресурсов пути: единственная `OneToMany` родителя на ребёнка.
     *
     * @param class-string<AbstractResource> $parent
     * @param class-string<AbstractResource> $child
     * @return array{string, string}
     * @throws \LogicException если связи нет или их несколько
     */
    private static function getRouteRelation(string $parent, string $child): array
    {
        $found = [];
        foreach ($parent::getRelationships() as $name => $relationship) {
            if ($relationship instanceof OneToMany && $relationship->resource === $child) {
                $found[$name] = [(string) $relationship->relation[0], (string) $relationship->relation[1]];
            }
        }
        if (\count($found) !== 1) {
            throw new \LogicException(
                message: "Route path {$parent} → {$child}: "
                    . ($found === [] ? 'no one-to-many relationship' : 'the relationship is ambiguous: ' . implode(', ', array_keys($found))),
            );
        }

        return array_values($found)[0];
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
     * соединением класса по виду связи: ONE_TO_ONE — EntitySharedJoinNode, MANY_TO_ONE — PreloadNode,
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
        $node = new ResourceNode(
            resource: $input['resource'],
            fields: $input['fields'],
            filters: $input['filters'],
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
            $class = match ($include['type']) {
                QueryParser::ONE_TO_ONE => EntitySharedJoinNode::class,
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
