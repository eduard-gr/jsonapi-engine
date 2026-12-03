<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;

/**
 * `score` для ManualInsertTest: ресурс создаёт свою модель сам (`InsertInterface`). Его чужой источник
 * (`RatingsSource`) вставку не реализует — и не должен: под узлом своей вставки источника нет.
 *
 * Фикстура запоминает вызовы `insert()` в `$calls` — только ради проверок теста; настоящий ресурс состояния между
 * вызовами не хранит.
 */
#[ResourceAttribute('id', column: RatingsSource::CERTIFICATE_ID)]
#[ResourceAttribute('score', column: RatingsSource::SCORE)]
final class SelfInsertingScoreResource extends AbstractResource implements InsertInterface
{
    /** @var list<array{attributes: array<string, mixed>, link: array<string, mixed>}> */
    public array $calls = [];

    #[\Override]
    public static function getType(): string
    {
        return 'score';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return RatingsSource::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $this->calls[] = ['attributes' => $operation->attributes->toArray(), 'link' => $link];

        return [RatingsSource::CERTIFICATE_ID => 40 + \count($this->calls)];
    }
}
