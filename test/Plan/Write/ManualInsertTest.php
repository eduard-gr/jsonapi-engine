<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Insert\ManualInsertResourceWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfInsertingScoreResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfInsertingWithoutPostResource;
use LogicException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../example/db/connection.php';

/**
 * Вставка методом ресурса (`Resource\InsertInterface`) через весь конвейер: `WritePlanner` ставит в ветвь `add`
 * лист `ManualInsertResourceNode` (и не требует от чужого источника ресурса `InsertForeignDataInterface`),
 * `WriterBuilder` отображает его в `ManualInsertResourceWriter` с объектом ресурса из контейнера, операция доходит до
 * `insert()`, ключи возвращаются наверх. Ошибки описания: интерфейс без `INSERT` в `getMethods()`.
 */
final class ManualInsertTest extends TestCase
{
    public function testPlannerPutsManualInsertNode(): void
    {
        $statements = self::getInsert();
        $place = new WritePlanner()->plan(resource: SelfInsertingScoreResource::class, statements: $statements)->input;

        self::assertInstanceOf(WriteOperationNode::class, $place);
        self::assertInstanceOf(ManualInsertResourceNode::class, $place->add);
        self::assertSame(SelfInsertingScoreResource::class, $place->add->resource);
    }

    public function testBuilderRunsInsertOfTheResource(): void
    {
        $resource = new SelfInsertingScoreResource();
        $statements = self::getInsert();
        $writer = new WriterBuilder(
            pdo: getPDO(),
            lock: false,
            container: new ArrayContainer(
                services: [$resource],
            ),
        )->getRoot(
            plan: new WritePlanner()->plan(resource: SelfInsertingScoreResource::class, statements: $statements),
            statements: $statements,
        );

        self::assertStringContainsString(
            (string) json_encode(ManualInsertResourceWriter::class),
            (string) json_encode($writer->explain()),
        );
        self::assertSame(
            [[RatingsSource::CERTIFICATE_ID => 41], [RatingsSource::CERTIFICATE_ID => 42]],
            $writer->execute(),
        );
        self::assertSame(
            [
                ['attributes' => ['score' => 5], 'link' => []],
                ['attributes' => ['score' => 7], 'link' => []],
            ],
            $resource->calls,
        );
    }

    public function testInsertInterfaceRequiresPost(): void
    {
        SelfInsertingScoreResource::validate();

        try {
            SelfInsertingWithoutPostResource::validate();
            self::fail('validate() must reject InsertInterface without POST');
        } catch (LogicException $exception) {
            self::assertStringContainsString('requires INSERT in getMethods()', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not allow INSERT');
        new WritePlanner()->plan(
            resource: SelfInsertingWithoutPostResource::class,
            statements: [
                new InsertOperation(
                    resource: SelfInsertingWithoutPostResource::class,
                    identity: null,
                    attributes: new AttributeValues(
                        values: ['score' => 5],
                    ),
                    references: new ReferenceValues(
                        values: [],
                    ),
                    relationships: [],
                ),
            ],
        );
    }

    /**
     * @return list<InsertOperation>
     */
    private static function getInsert(): array
    {
        return new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: SelfInsertingScoreResource::class)]),
            document: [
                'data' => [
                    ['type' => 'score', 'attributes' => ['score' => 5]],
                    ['type' => 'score', 'attributes' => ['score' => 7]],
                ],
            ],
        );
    }
}
