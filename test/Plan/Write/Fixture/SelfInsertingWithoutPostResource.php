<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;

/**
 * Ошибка описания для ManualInsertTest: ресурс реализует `InsertInterface`, но `INSERT` в `METHODS` не разрешает —
 * метод есть, а вызвать его нельзя. `Resource::validate()` и планировщик записи обязаны это заметить.
 */
final class SelfInsertingWithoutPostResource extends Resource implements InsertInterface
{
    public const string TYPE = 'score';

    public const string ID = 'id';
    public const string SCORE = 'score';

    public const array ATTRIBUTES = [
        self::ID => ['column' => RatingsSource::CERTIFICATE_ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::SCORE => ['column' => RatingsSource::SCORE, 'type' => self::INT],
    ];

    public static function getModel(): string
    {
        return RatingsSource::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        return [RatingsSource::CERTIFICATE_ID => 1];
    }
}
