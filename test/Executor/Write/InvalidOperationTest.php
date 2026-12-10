<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write;

use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteInvalidOperationException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Executor\Write\WriteOperationWriter;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\LocalIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;
use PHPUnit\Framework\TestCase;

/**
 * Отказ операции правилом ресурса: метод своей записи видит операцию со всем поддеревом и бросает
 * `InvalidOperationException`; развилка места превращает его в ошибку клиента 400 с типом и именем ресурса.
 */
final class InvalidOperationTest extends TestCase
{
    /**
     * Ветвь вставки ведёт себя как `insert()` ресурса с правилом «сертификату нужен хотя бы один домен».
     */
    public function testRefusalOfTheResourceBecomesAClientError(): void
    {
        $writer = self::getWriter();

        try {
            $writer->push(self::getCertificate(domains: []));
            self::fail('WriteInvalidOperationException expected');
        } catch (WriteInvalidOperationException $exception) {
            self::assertSame(
                [
                    'status' => '400',
                    'title' => 'Invalid operation',
                    'detail' => 'a certificate needs a domain',
                    'meta' => ['type' => 'certificate', 'lid' => 'c1'],
                ],
                $exception->toError(),
            );
            self::assertNull($exception->getPointer());
            self::assertInstanceOf(InvalidOperationException::class, $exception->getPrevious());
        }
    }

    /**
     * Правило выполнено — метод возвращает ключи, как обычно.
     */
    public function testOperationThatFitsTheRuleIsWritten(): void
    {
        $domain = new InsertOperation(
            resource: DomainResource::class,
            identity: null,
            attributes: new AttributeValues(),
            references: new ReferenceValues(),
            relationships: [],
        );

        self::assertSame(['id' => 7], self::getWriter()->push(self::getCertificate(domains: [$domain])));
    }

    private static function getWriter(): WriteOperationWriter
    {
        return new WriteOperationWriter(
            resource: CertificateResource::class,
            // Вместо узла своей записи: читает состав документа из операции, как `insert()` ресурса
            add: new class implements PushExecutorInterface {
                #[\Override]
                public function push(WriteOperation $operation, array $link = []): array
                {
                    if (!$operation->hasChildren(name: 'domains')) {
                        throw new InvalidOperationException(detail: 'a certificate needs a domain');
                    }

                    return ['id' => 7];
                }

                #[\Override]
                public function explain(): array
                {
                    return ['node' => self::class];
                }
            },
            update: null,
            keep: null,
            remove: null,
        );
    }

    /**
     * @param list<InsertOperation> $domains
     */
    private static function getCertificate(array $domains): InsertOperation
    {
        return new InsertOperation(
            resource: CertificateResource::class,
            identity: new LocalIdentity(
                lid: 'c1',
            ),
            attributes: new AttributeValues(),
            references: new ReferenceValues(),
            relationships: [
                'domains' => new RelationshipOperation(
                    replace: false,
                    children: $domains,
                ),
            ],
        );
    }
}
