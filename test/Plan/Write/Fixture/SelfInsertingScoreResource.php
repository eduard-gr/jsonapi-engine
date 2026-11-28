<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;

/**
 * `score` для ManualInsertTest: ресурс создаёт свою модель сам (`InsertInterface`). Его чужой источник
 * (`RatingsSource`) вставку не реализует — и не должен: под узлом своей вставки источника нет.
 *
 * Фикстура запоминает вызовы `insert()` в `$calls` — только ради проверок теста; настоящий ресурс состояния между
 * вызовами не хранит.
 */
final class SelfInsertingScoreResource extends Resource implements InsertInterface
{
    public const string TYPE = 'score';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string SCORE = 'score';

    public const array ATTRIBUTES = [
        self::ID => ['column' => RatingsSource::CERTIFICATE_ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::SCORE => ['column' => RatingsSource::SCORE, 'type' => self::INT],
    ];

    /** @var list<array{attributes: array<string, mixed>, link: array<string, mixed>}> */
    public array $calls = [];

    public static function getModel(): string
    {
        return RatingsSource::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $this->calls[] = ['attributes' => $operation->attributes, 'link' => $link];

        return [RatingsSource::CERTIFICATE_ID => 40 + \count($this->calls)];
    }
}
