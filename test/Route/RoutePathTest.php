<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route;

use Ggs\JsonApiEngine\Route\RouteLink;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Plan\Select\Fixture\ForeignNoteResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetTagResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\TagNoteResource;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Путь маршрута (`RoutePath`): две фабрики — к ресурсу и к коллекции, запрашиваемый ресурс и его id, предки со
 * связями от ближайшего; ошибки пути — где не хватает id, где он лишний и где звенья не связаны ресурсами.
 */
final class RoutePathTest extends TestCase
{
    public function testPathToResource(): void
    {
        $path = RoutePath::ofResource(segments: self::getSegments(ids: [1, 10, 100]));

        self::assertSame(TagNoteResource::class, $path->getResource());
        self::assertSame(100, $path->getId());
        // Предки от ближайшего: ключ — у предка, колонка связи — у его ребёнка по пути
        self::assertEquals(
            [
                new RouteLink(
                    resource: AssetTagResource::class,
                    id: 10,
                    key: 'id',
                    column: 'asset_tag_id',
                ),
                new RouteLink(
                    resource: AssetResource::class,
                    id: 1,
                    key: 'id',
                    column: 'asset_id',
                ),
            ],
            $path->getLinks(),
        );
    }

    public function testPathToCollection(): void
    {
        $path = RoutePath::ofCollection(segments: self::getSegments(ids: [1, 10, null]));

        self::assertSame(TagNoteResource::class, $path->getResource());
        self::assertNull($path->getId());
        self::assertCount(2, $path->getLinks());
    }

    public function testPathOfOneSegmentHasNoLinks(): void
    {
        $segment = new RouteSegment(
            resource: AssetResource::class,
            id: 2,
        );

        self::assertSame([], RoutePath::ofResource(segments: [$segment])->getLinks());
    }

    /**
     * @return iterable<string, array{string, list<?int>, string}>
     */
    public static function getInvalidPaths(): iterable
    {
        yield 'resource without its id' => ['ofResource', [1, 10, null], 'needs its id'];
        yield 'collection with an id' => ['ofCollection', [1, 10, 100], 'can not have its id'];
        yield 'ancestor without an id' => ['ofCollection', [1, null, null], 'needs its id'];
        yield 'far ancestor without an id' => ['ofResource', [null, 10, 100], 'needs its id'];
    }

    /**
     * @param list<?int> $ids
     */
    #[DataProvider('getInvalidPaths')]
    public function testIdsMustFitTheKindOfPath(string $factory, array $ids, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        RoutePath::$factory(segments: self::getSegments(ids: $ids));
    }

    public function testEmptyPathIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('at least one segment');
        RoutePath::ofCollection(segments: []);
    }

    /**
     * @return iterable<string, array{class-string, class-string, string}>
     */
    public static function getUnrelatedResources(): iterable
    {
        // Объект не объявляет связи на заметку: путь не описан ресурсами
        yield 'no relationship' => [AssetResource::class, TagNoteResource::class, 'no owner-side relationship'];
        // Связь объявлена в обратную сторону: у метки на объект
        yield 'wrong direction' => [AssetTagResource::class, AssetResource::class, 'no owner-side relationship'];
        yield 'foreign data source' => [AssetResource::class, ForeignNoteResource::class, 'foreign data source'];
    }

    /**
     * @param class-string $parent
     * @param class-string $child
     */
    #[DataProvider('getUnrelatedResources')]
    public function testNeighboursMustBeRelated(string $parent, string $child, string $message): void
    {
        $path = RoutePath::ofCollection(
            segments: [
                new RouteSegment(
                    resource: $parent,
                    id: 1,
                ),
                new RouteSegment(
                    resource: $child,
                ),
            ],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $path->getLinks();
    }

    /**
     * Звенья `asset → asset-tag → tag-note` с данными id.
     *
     * @param list<?int> $ids
     * @return list<RouteSegment>
     */
    private static function getSegments(array $ids): array
    {
        return array_map(
            static fn(string $resource, ?int $id): RouteSegment => new RouteSegment(
                resource: $resource,
                id: $id,
            ),
            [AssetResource::class, AssetTagResource::class, TagNoteResource::class],
            $ids,
        );
    }
}
