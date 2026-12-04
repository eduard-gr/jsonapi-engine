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
 * Параметры маршрута парсер не разбирает — их получает планировщик (`plan()`):
 *  - `id` — один ресурс по адресу (`GET /assets/{id}`): корневому ресурсу добавляется условие
 *    `<первичный ключ> = id` (фильтр `eq` в его узле — объявлять фильтр по `id` у ресурса не нужно; условие стоит и
 *    в цепочке предков детей), а над планом встаёт `SingleResourceNode`: документ с `data`-объектом, нет ресурса —
 *    404;
 *  - `parent`, `relationship`, `parent_id` — чтение под родителем (`GET /assets/{id}/tags`), та же тройка, что у
 *    записи (`Plan\Write\WritePlanner::plan()`): запрос родителя по id становится дальним предком корневой строки
 *    (`BuildSqlPass`) — дети отбираются по связи без атрибута родителя у ребёнка, — а над планом встаёт
 *    `EntityRouteParentCheckNode`: нет родителя — 404, а не пустой список. Связь — `OneToMany` родителя на корневой
 *    ресурс; обе стороны — сущности.
 * Оба сочетаются (`GET /assets/{id}/tags/{id}`). Значения — целые: что строка из адреса — число, проверяет
 * вызывающий (маршрутизатор). Они лежат в плане, как и значения фильтров. Обе обёртки ставятся только над
 * результатом последнего шага (`sql`); деревья остальных шагов — без них.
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
     * @param TreeResource                        $tree         дерево запроса от QueryParser
     * @param int|null                            $id           id из адреса: читается один ресурс (см. описание
     *                                                          класса)
     * @param class-string<AbstractResource>|null $parent       родитель вложенного маршрута
     * @param string|null                         $relationship имя связи родителя, под которой читается корень
     * @param int|null                            $parent_id    id родителя из адреса
     * @return array<string, SingleResourceNode|EntityRouteParentCheckNode|ResourceNode|EntityScanNodeDraft|EntityScanNode|ForeignDataScanNode|JoinNode>
     *         название шага => дерево после него ('nodes' — дерево сразу после fromTree()); обёртки маршрута — только
     *         у 'sql'
     * @throws \LogicException если родитель назван не полностью, связь не `OneToMany` родителя на корневой ресурс или
     *                         одна из сторон — чужой источник
     */
    public function plan(
        array $tree,
        ?int $id = null,
        ?string $parent = null,
        ?string $relationship = null,
        ?int $parent_id = null,
    ): array {
        $resource = $tree['resource'] ?? throw new \LogicException(message: 'Query tree resource is missing keys: resource');
        if ($id !== null) {
            // Условие по первичному ключу — обычный фильтр корневого ресурса: объявлять его у ресурса не нужно
            $tree['filters'][] = self::getIdentityFilter(resource: $resource, id: $id);
        }
        $route = $parent === null
            ? null
            : self::getRouteParent(parent: $parent, relationship: $relationship, parent_id: $parent_id, resource: $resource);

        // Дерево запроса → узлы; дальше только узлы
        $plan = $this->fromTree(input: $tree);

        // Результат каждого шага сохраняется: узлы иммутабельны, следующий шаг его не испортит
        $result = ['nodes' => $plan];
        foreach ($this->getSteps(ancestors: $route === null ? [] : [$route]) as $name => $step) {
            $plan = $step(plan: $plan);
            $result[$name] = $plan;
        }

        // Обёртки маршрута — над готовым планом: проверка родителя ниже, один ресурс — самым верхом
        if ($route !== null) {
            if (!$plan instanceof EntityScanNode && !$plan instanceof JoinNode) {
                throw new \LogicException(message: "Route parent {$parent}: the plan of {$resource} has no query to restrict");
            }
            $plan = new EntityRouteParentCheckNode(
                parent: $route['node']->withSelect(),
                id: (int) $parent_id,
                name: (string) $relationship,
                input: $plan,
            );
        }
        if ($id !== null) {
            if ($plan instanceof ResourceNode || $plan instanceof EntityScanNodeDraft) {
                throw new \LogicException(message: "Single resource {$resource}: the plan did not pass the sql step");
            }
            $plan = new SingleResourceNode(
                resource: $resource,
                id: $id,
                input: $plan,
            );
        }
        $result['sql'] = $plan;

        return $result;
    }

    /**
     * Условие «первичный ключ равен id» в виде фильтра дерева запроса.
     *
     * @param class-string<AbstractResource> $resource
     * @return array{attribute: string, operator: string, value: int}
     */
    private static function getIdentityFilter(string $resource, int $id): array
    {
        return ['attribute' => $resource::getPrimaryAttribute(), 'operator' => Operator::Eq->value, 'value' => $id];
    }

    /**
     * Родитель вложенного маршрута как предок корневой строки: запрос строки родителя по id (без полей — в теле CTE
     * и в проверке нужен только ключ), ключ связи у родителя и колонка связи у ребёнка.
     *
     * @param class-string<AbstractResource> $parent
     * @param class-string<AbstractResource> $resource корневой ресурс дерева
     * @return Ancestor
     * @throws \LogicException см. plan()
     */
    private static function getRouteParent(string $parent, ?string $relationship, ?int $parent_id, string $resource): array
    {
        if ($relationship === null || $parent_id === null) {
            throw new \LogicException(message: "Route parent {$parent}: relationship and parent_id are required");
        }
        $definition = $parent::getRelationship($relationship)
            ?? throw new \LogicException(message: "{$parent}: unknown relationship {$relationship}");
        if (!$definition instanceof OneToMany || $definition->resource !== $resource) {
            throw new \LogicException(message: "{$parent}::{$relationship} is not a one-to-many relationship to {$resource}");
        }
        if (ModelTree::of($parent)->isForeignData() || ModelTree::of($resource)->isForeignData()) {
            throw new \LogicException(
                message: "Route {$parent} → {$resource}: a route parent is checked by SQL, with a foreign data source "
                    . 'the route arguments go to the source as is — plan without the parent',
            );
        }

        $node = new ResourceNode(
            resource: $parent,
            filters: [self::getIdentityFilter(resource: $parent, id: $parent_id)],
        );

        return [
            'node' => new EntityScanNodeDraft(
                input: $node,
            ),
            'resource' => $node,
            'key' => (string) $definition->relation[0],
            'column' => (string) $definition->relation[1],
        ];
    }

    /**
     * Шаги по порядку: имя шага => PassInterface. Порядок важен — каждый шаг рассчитан на результат предыдущих.
     *
     * @param list<Ancestor> $ancestors предки корня плана: родитель вложенного маршрута или пусто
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
