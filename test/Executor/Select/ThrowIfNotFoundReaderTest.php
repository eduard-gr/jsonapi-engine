<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Select;

use Generator;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Ggs\JsonApiEngine\Executor\PullExecutorInterface;
use Ggs\JsonApiEngine\Executor\Select\EntityThrowIfRouteNotFoundReader;
use Ggs\JsonApiEngine\Executor\Select\ThrowIfNotFoundReader;
use PHPUnit\Framework\TestCase;

/**
 * Читатели маршрута: `ThrowIfNotFoundReader` (пустой поток — 404) и `EntityThrowIfRouteNotFoundReader` (пустой поток
 * — запрос цепочки: нет строки — 404). Оба потоковые, вход читают один раз и отдают как есть; запрос цепочки
 * не выполняется, пока во входе есть хоть один элемент.
 */
final class ThrowIfNotFoundReaderTest extends TestCase
{
    public function testStreamPassesUnchangedAndIsReadOnce(): void
    {
        $items = [self::getRecord(id: 1), self::getRecord(id: 2)];
        $source = self::getSource(items: $items);

        $reader = new ThrowIfNotFoundReader(
            source: $source,
            type: 'asset',
            id: 1,
        );

        self::assertSame($items, iterator_to_array($reader, false));
        self::assertSame(1, $source->runs);
    }

    public function testEmptyStreamIsNotFound(): void
    {
        $reader = new ThrowIfNotFoundReader(
            source: self::getSource(items: []),
            type: 'asset',
            id: 7,
        );

        try {
            iterator_to_array($reader, false);
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset', $exception->type);
            self::assertSame(7, $exception->id);
        }
    }

    public function testChainIsNotReadWhileCollectionHasResources(): void
    {
        $items = [self::getRecord(id: 10), self::getRecord(id: 11)];
        $source = self::getSource(items: $items);
        $chain = self::getSource(items: [['t0_id' => 1]]);

        $reader = new EntityThrowIfRouteNotFoundReader(
            chain: $chain,
            source: $source,
            type: 'asset',
            id: 1,
        );

        self::assertSame($items, iterator_to_array($reader, false));
        self::assertSame(1, $source->runs);
        self::assertSame(0, $chain->runs);
    }

    public function testEmptyCollectionUnderExistingChainIsEmpty(): void
    {
        $chain = self::getSource(items: [['t0_id' => 3]]);

        $reader = new EntityThrowIfRouteNotFoundReader(
            chain: $chain,
            source: self::getSource(items: []),
            type: 'asset',
            id: 3,
        );

        self::assertSame([], iterator_to_array($reader, false));
        self::assertSame(1, $chain->runs);
    }

    public function testEmptyCollectionWithoutChainIsNotFound(): void
    {
        $reader = new EntityThrowIfRouteNotFoundReader(
            chain: self::getSource(items: []),
            source: self::getSource(items: []),
            type: 'asset',
            id: 999,
        );

        try {
            iterator_to_array($reader, false);
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset', $exception->type);
            self::assertSame(999, $exception->id);
        }
    }

    private static function getRecord(int $id): ResourceRecord
    {
        return new ResourceRecord(id: $id, type: 'asset', attributes: [], relationships: [], keys: []);
    }

    /**
     * Источник, который считает, сколько раз его начали читать.
     *
     * @param list<mixed> $items
     */
    private static function getSource(array $items): CountingSource
    {
        return new CountingSource(
            items: $items,
        );
    }
}

/**
 * Поток заданных элементов; `runs` — сколько раз чтение началось.
 */
final class CountingSource implements PullExecutorInterface
{
    public int $runs = 0;

    /**
     * @param list<mixed> $items
     */
    public function __construct(
        private readonly array $items,
    ) {}

    #[\Override]
    public function explain(): array
    {
        return ['node' => self::class];
    }

    #[\Override]
    public function getIterator(): Generator
    {
        $this->runs++;
        yield from $this->items;
    }
}
