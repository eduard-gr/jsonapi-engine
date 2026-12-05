<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Route;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\ModelTree;
use LogicException;

/**
 * Путь вложенного маршрута: звенья от дальнего предка до запрашиваемого ресурса. Последнее звено — то, что
 * запрашивают; все до него — через что к нему пришли.
 *
 *     // GET /certificates/1/domains/2
 *     RoutePath::ofResource(
 *         segments: [
 *             new RouteSegment(
 *                 resource: CertificateResource::class,
 *                 id: 1,
 *             ),
 *             new RouteSegment(
 *                 resource: DomainResource::class,
 *                 id: 2,
 *             ),
 *         ],
 *     );
 *
 *     // GET /certificates/1/domains — у последнего звена id нет
 *     RoutePath::ofCollection(
 *         segments: [
 *             new RouteSegment(
 *                 resource: CertificateResource::class,
 *                 id: 1,
 *             ),
 *             new RouteSegment(
 *                 resource: DomainResource::class,
 *             ),
 *         ],
 *     );
 *
 * Поток: звенья → проверенный путь → `getLinks()` — предки со связями, от ближайшего. Один и тот же объект получают
 * `Plan\Select\SelectPlanner::plan()` и `Plan\Write\WritePlanner::plan()`: правила пути живут здесь, планировщики
 * только строят из готовых звеньев своё.
 *
 * Две фабрики вместо конструктора — чтобы намерение было видно в коде и забытый id не менял смысл молча:
 *  - `ofResource()` — один ресурс по адресу: id обязателен у каждого звена, включая последнее;
 *  - `ofCollection()` — коллекция: id обязателен у предков, у последнего звена его быть не должно.
 * Значения лежат в пути и вместе с ним попадают в план: план строится на адрес. При записи тот же путь получает и
 * парсер (`InsertDocumentParser`, `UpdateDocumentParser`, `DeleteDocumentParser`, метод `parse()`): ресурс точки входа, а у PATCH и DELETE и его id, он берёт из последнего звена.
 *
 * Связь соседних звеньев (`getLinks()`) — объявленная связь предка на следующий ресурс пути по владению: первичный
 * ключ на стороне предка (`OneToMany` или владеющая `OneToOne`). Связь должна быть ровно одна: нет — путь не описан
 * ресурсами, несколько — выбрать нельзя (пока не решается). Обе стороны — сущности: с чужим источником
 * (`Model\ForeignDataSource`) предок не проверяется SQL, его аргументы маршрута уходят источнику как есть.
 *
 * Любое нарушение — `LogicException`: путь пишет код приложения, это ошибка кода, а не клиента. Иммутабелен.
 */
final readonly class RoutePath
{
    /**
     * @param non-empty-list<RouteSegment> $segments
     */
    private function __construct(
        public array $segments,
    ) {}

    /**
     * Путь к одному ресурсу: `GET /certificates/1/domains/2`, `PATCH /domains/2`.
     *
     * @param list<RouteSegment> $segments звенья от дальнего предка до ресурса; id — у каждого
     * @throws LogicException если звеньев нет или у какого-то нет id
     */
    public static function ofResource(array $segments): self
    {
        $path = self::of(segments: $segments);
        if ($path->getId() === null) {
            throw new LogicException("Route path to the resource {$path->getResource()} needs its id");
        }

        return $path;
    }

    /**
     * Путь к коллекции: `GET /certificates/1/domains`, `POST /certificates/1/domains`.
     *
     * @param list<RouteSegment> $segments звенья от дальнего предка до ресурса коллекции; id — у каждого, кроме
     *                                     последнего
     * @throws LogicException если звеньев нет, у предка нет id или id есть у последнего звена
     */
    public static function ofCollection(array $segments): self
    {
        $path = self::of(segments: $segments);
        if ($path->getId() !== null) {
            throw new LogicException("Route path to the collection of {$path->getResource()} can not have its id: use ofResource()");
        }

        return $path;
    }

    /**
     * Запрашиваемый ресурс: ресурс последнего звена.
     *
     * @return class-string<AbstractResource>
     */
    public function getResource(): string
    {
        return $this->segments[\count($this->segments) - 1]->resource;
    }

    /**
     * id запрашиваемого ресурса; null — запрашивают коллекцию.
     */
    public function getId(): ?int
    {
        return $this->segments[\count($this->segments) - 1]->id;
    }

    /**
     * Предки запрашиваемого ресурса со связями, от ближайшего (родитель) к дальнему; пусто — предков нет.
     *
     * @return list<RouteLink>
     * @throws LogicException если соседние звенья не связаны единственной связью по владению или одна из сторон —
     *                        чужой источник
     */
    public function getLinks(): array
    {
        $links = [];
        foreach (\array_slice($this->segments, 0, -1) as $position => $segment) {
            $parent = $segment->resource;
            $child = $this->segments[$position + 1]->resource;
            if (ModelTree::of($parent)->isForeignData() || ModelTree::of($child)->isForeignData()) {
                throw new LogicException(
                    "Route path {$parent} → {$child}: an ancestor is checked by SQL, with a foreign data source the route "
                    . 'arguments go to the source as is — plan without the ancestor',
                );
            }
            [$key, $column] = self::getRelation(parent: $parent, child: $child);
            // От ближайшего: каждый следующий (более близкий) предок встаёт перед уже собранными
            array_unshift($links, new RouteLink(
                resource: $parent,
                id: (int) $segment->id,
                key: $key,
                column: $column,
            ));
        }

        return $links;
    }

    /**
     * @param list<RouteSegment> $segments
     * @throws LogicException если звеньев нет или у предка нет id
     */
    private static function of(array $segments): self
    {
        if ($segments === []) {
            throw new LogicException('Route path needs at least one segment');
        }
        foreach (\array_slice($segments, 0, -1) as $segment) {
            if ($segment->id === null) {
                throw new LogicException("Route path: the ancestor {$segment->resource} needs its id");
            }
        }

        return new self(
            segments: $segments,
        );
    }

    /**
     * Колонки связи соседних звеньев: единственная связь предка на ребёнка по владению.
     *
     * @param class-string<AbstractResource> $parent
     * @param class-string<AbstractResource> $child
     * @return array{string, string} [ключ у предка, колонка связи у ребёнка]
     * @throws LogicException если связи нет или их несколько
     */
    private static function getRelation(string $parent, string $child): array
    {
        $found = [];
        foreach ($parent::getRelationships() as $name => $relationship) {
            if ($relationship->resource === $child && $relationship->relation[0] === $parent::getPrimaryKeyColumnName()) {
                $found[$name] = [$relationship->relation[0], $relationship->relation[1]];
            }
        }
        if (\count($found) !== 1) {
            throw new LogicException(
                "Route path {$parent} → {$child}: "
                . ($found === [] ? 'no owner-side relationship' : 'the relationship is ambiguous: ' . implode(', ', array_keys($found))),
            );
        }

        return array_values($found)[0];
    }
}
