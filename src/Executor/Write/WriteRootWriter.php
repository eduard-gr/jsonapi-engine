<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;

/**
 * Корень записи: проверки по всему запросу, затем каждый корень дерева операций в одно дерево исполнителей. Проверка
 * родителя вложенного маршрута проходит один раз и до первой записи, а не на каждом корне. Сам не исполнитель уровня
 * ресурсов: сверху ему ничего не приходит. Строит `WriterBuilder::getRoot()` по `WriteRootNode`.
 *
 * Поток: `route->link()` (проверка родителя, колонки связи; null — маршрут не вложенный) → `root->push(корень, link)`
 * по очереди → `list<ключи корня>`.
 *
 * Транзакцию не открывает: атомарность — у вызывающего. Без общей транзакции отказ посередине (404 чужого ребёнка,
 * 400 от метода ресурса, нарушение ограничения базы, другая ошибка базы) оставляет записанным всё, что выполнено до него, включая корни списка POST,
 * которые шли раньше. Транзакция должна охватывать весь вызов: при любом исходе после отката база прежняя. Чего она
 * не вернёт — внешние действия методов ресурсов (`Resource\InsertInterface` и другие: письма, вызовы сервисов):
 * их место — после фиксации или в коде, который сначала проверяет всё целиком (`example/aggregate-usecase.php`).
 */
final readonly class WriteRootWriter
{
    /**
     * @param list<WriteOperation> $statements разобранный запрос клиента — корни дерева операций
     */
    public function __construct(
        private PushExecutorInterface $root,
        private array $statements,
        private ?EntityRouteParentWriter $route,
    ) {}

    /**
     * @return list<array<string, mixed>>
     * @throws WriteNotFoundException родителя из маршрута нет; ресурса нет или он чужой при выполнении дерева
     */
    public function execute(): array
    {
        $link = $this->route?->link() ?? [];

        return array_map(
            fn(WriteOperation $operation): array => $this->root->push($operation, $link),
            $this->statements,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function explain(): array
    {
        return [
            'node' => static::class,
            'statements' => count($this->statements),
            ...($this->route === null ? [] : ['route' => $this->route->explain()]),
            'root' => $this->root->explain(),
        ];
    }
}
