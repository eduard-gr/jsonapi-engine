<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Select;

use ArrayIterator;
use Generator;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Executor\PullExecutorInterface;
use Ggs\JsonApiEngine\Executor\Select\EntitySharedJoinReader;
use PHPUnit\Framework\TestCase;

/**
 * EntitySharedJoinReader: на каждую строку — ровно один элемент; связь пишется главному, пустой inner даёт
 * `data: null`; главного ресурса в строке может не быть (он сам 1:1 уровнем выше) — тогда наверх идёт null.
 */
final class EntitySharedJoinReaderTest extends TestCase
{
    /**
     * Три уровня 1:1 в одной строке, asset → vehicle → registration: у объекта 1 есть всё, у объекта 2 нет
     * свидетельства, у объекта 3 нет машины (средний уровень) — раньше на такой строке был вызов метода на null
     */
    public function testAbsentOuterPassesAsNull(): void
    {
        $assets = [self::getRecord(1, 'asset'), self::getRecord(2, 'asset'), self::getRecord(3, 'asset')];
        $vehicles = [self::getRecord(1, 'vehicle'), self::getRecord(2, 'vehicle'), null];
        $registrations = [self::getRecord(1, 'vehicle-registration'), null, null];

        $join = new EntitySharedJoinReader(
            outer: self::getSource(items: $assets),
            inner: new EntitySharedJoinReader(
                outer: self::getSource(items: $vehicles),
                inner: self::getSource(items: $registrations),
                name: 'registration',
            ),
            name: 'vehicle',
        );

        self::assertSame($assets, iterator_to_array($join, false));
        self::assertSame(
            [['data' => ['id' => '1', 'type' => 'vehicle']], ['data' => ['id' => '2', 'type' => 'vehicle']], ['data' => null]],
            array_map(
                static fn(ResourceRecord $asset): array => $asset->jsonSerialize()['relationships']['vehicle'],
                $assets,
            ),
        );
        self::assertSame(
            ['data' => ['id' => '1', 'type' => 'vehicle-registration']],
            $vehicles[0]->jsonSerialize()['relationships']['registration'],
        );
        self::assertSame(['data' => null], $vehicles[1]->jsonSerialize()['relationships']['registration']);
    }

    private static function getRecord(int $id, string $type): ResourceRecord
    {
        return new ResourceRecord(
            id: $id,
            type: $type,
            attributes: [],
            relationships: [],
        );
    }

    /**
     * @param list<?ResourceRecord> $items
     */
    private static function getSource(array $items): PullExecutorInterface
    {
        return new class ($items) implements PullExecutorInterface {
            /** @param list<?ResourceRecord> $items */
            public function __construct(private array $items) {}

            public function explain(): array
            {
                return ['node' => 'items'];
            }

            public function getIterator(): Generator
            {
                yield from new ArrayIterator($this->items);
            }
        };
    }
}
