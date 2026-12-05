<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write;

use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Parser\Write\Fixture\RequiredInvalidResource;
use Ggs\JsonApiEngine\Test\Parser\Write\Fixture\RequiredPumpResource;
use Ggs\JsonApiEngine\Test\Parser\Write\Fixture\RequiredStationResource;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Обязательные атрибуты и связи (`required` — маска `AbstractResource::INSERT` и `AbstractResource::UPDATE`): `WriteDocumentParser`
 * отклоняет неполный документ до первого запроса (400 с указателем), правило действует по операции ресурса — у
 * нового и у изменяемого своё, — в том числе для ресурса из `included`; ошибки описания ловит `AbstractResource::validate()`.
 */
final class RequiredTest extends TestCase
{
    public function testCompleteDocumentsAreAccepted(): void
    {

        $statements = new InsertDocumentParser()->parse(document: self::getPost(), route: RoutePath::ofCollection(segments: [new RouteSegment(resource: RequiredStationResource::class)]));
        self::assertCount(1, $statements);

        // PATCH: обязательное только при вставке можно не присылать, `status` — нужен
        $update = new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'station', 'id' => '1', 'attributes' => ['status' => 'ACTIVE']]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: RequiredStationResource::class, id: '1')]),
        );
        self::assertSame(['status' => 'ACTIVE'], $update->attributes->toArray());

        // PATCH может обнулить `currency`: он `nullable`, а обязателен только при вставке
        $update = new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'station', 'id' => '1', 'attributes' => ['status' => 'ACTIVE', 'currency' => null]]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: RequiredStationResource::class, id: '1')]),
        );
        self::assertNull($update->attributes->getValue('currency'));

        // PATCH может удалить последнего ребёнка: связь обязательна только при вставке
        $update = new UpdateDocumentParser()->parse(
            document: ['data' => [
                'type' => 'station',
                'id' => '1',
                'attributes' => ['status' => 'ACTIVE'],
                'relationships' => ['pumps' => ['data' => []], 'provider' => ['data' => null]],
            ]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: RequiredStationResource::class, id: '1')]),
        );
        self::assertSame([], $update->relationships['pumps']->children);
    }

    /**
     * @param 'insert'|'update'    $method
     * @param array<string, mixed> $document
     */
    #[DataProvider('getIncompleteDocuments')]
    public function testIncompleteDocumentIsRejected(string $method, array $document, string $pointer, string $detail): void
    {
        try {
            if ($method === 'insert') {
                new InsertDocumentParser()->parse(document: $document, route: RoutePath::ofCollection(segments: [new RouteSegment(resource: RequiredStationResource::class)]));
            } else {
                new UpdateDocumentParser()->parse(document: $document, route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: RequiredStationResource::class, id: '1')]));
            }
            self::fail('an incomplete document must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame($pointer, $exception->pointer);
            self::assertStringContainsString($detail, $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string, string}>
     */
    public static function getIncompleteDocuments(): array
    {
        $post = self::getPost();
        $without_attribute = $post;
        unset($without_attribute['data']['attributes']['code']);
        $without_attributes = $post;
        unset($without_attributes['data']['attributes']);
        $without_nullable = $post;
        unset($without_nullable['data']['attributes']['currency']);
        $null_nullable = $post;
        $null_nullable['data']['attributes']['currency'] = null;
        $without_reference = $post;
        unset($without_reference['data']['relationships']['provider']);
        $null_reference = $post;
        $null_reference['data']['relationships']['provider']['data'] = null;
        $without_children = $post;
        unset($without_children['data']['relationships']['pumps']);
        $empty_children = $post;
        $empty_children['data']['relationships']['pumps']['data'] = [];
        $empty_children['included'] = [];
        $without_relationships = $post;
        unset($without_relationships['data']['relationships']);
        $without_relationships['included'] = [];
        $child_without_attribute = $post;
        unset($child_without_attribute['included'][0]['attributes']);

        return [
            'POST: attribute required on insert is missing' => [
                'insert', $without_attribute, '/data/attributes', 'attribute code of station is required',
            ],
            'POST: no attributes member at all' => [
                'insert', $without_attributes, '/data', 'attribute code of station is required',
            ],
            'POST: required nullable attribute is missing' => [
                'insert', $without_nullable, '/data/attributes', 'attribute currency of station is required',
            ],
            'POST: required nullable attribute is null' => [
                'insert', $null_nullable, '/data/attributes/currency', 'attribute currency of station is required and can not be null',
            ],
            'POST: foreign key relationship is missing' => [
                'insert', $without_reference, '/data/relationships', 'relationship provider of station is required',
            ],
            'POST: foreign key relationship is null' => [
                'insert', $null_reference, '/data/relationships/provider/data', 'can not be empty',
            ],
            'POST: owned relationship is missing' => [
                'insert', $without_children, '/data/relationships', 'relationship pumps of station is required',
            ],
            'POST: owned relationship is an empty list' => [
                'insert', $empty_children, '/data/relationships/pumps/data', 'can not be empty',
            ],
            'POST: no relationships member at all' => [
                'insert', $without_relationships, '/data', 'relationship provider of station is required',
            ],
            'POST: new child from included lacks its required attribute' => [
                'insert', $child_without_attribute, '/included/0', 'attribute name of pump is required',
            ],
            'PATCH: attribute required on update is missing' => [
                'update',
                ['data' => ['type' => 'station', 'id' => '1', 'attributes' => ['code' => 'X']]],
                '/data/attributes',
                'attribute status of station is required',
            ],
            'PATCH: new child by lid lacks its required attribute' => [
                'update',
                [
                    'data' => [
                        'type' => 'station',
                        'id' => '1',
                        'attributes' => ['status' => 'ACTIVE'],
                        'relationships' => ['pumps' => ['data' => [['type' => 'pump', 'lid' => 'p1', 'meta' => ['op' => 'add']]]]],
                    ],
                    'included' => [['type' => 'pump', 'lid' => 'p1', 'attributes' => []]],
                ],
                '/included/0/attributes',
                'attribute name of pump is required',
            ],
        ];
    }

    public function testDescriptionRules(): void
    {
        RequiredStationResource::validate();
        RequiredPumpResource::validate();

        try {
            RequiredInvalidResource::validate();
            self::fail('validate() must reject a wrong required');
        } catch (LogicException $exception) {
            foreach ([
                'attribute id: PRIMARY attribute can not be required',
                'attribute code: a required attribute must have WRITE',
                'attribute status: required must be a mask of INSERT and UPDATE',
                'attribute currency: required names a method that getMethods() does not allow',
                'relationship provider: required must be a mask of INSERT and UPDATE',
            ] as $error) {
                self::assertStringContainsString($error, $exception->getMessage());
            }
        }
    }

    /**
     * Полный `POST /stations`: все обязательные атрибуты и связи.
     *
     * @return array<string, mixed>
     */
    private static function getPost(): array
    {
        return [
            'data' => [
                'type' => 'station',
                'attributes' => ['code' => 'ST-1', 'status' => 'ACTIVE', 'currency' => 'EUR'],
                'relationships' => [
                    'provider' => ['data' => ['type' => 'provider', 'id' => '1']],
                    'pumps' => ['data' => [['type' => 'pump', 'lid' => 'p1']]],
                ],
            ],
            'included' => [['type' => 'pump', 'lid' => 'p1', 'attributes' => ['name' => 'pump one']]],
        ];
    }
}
