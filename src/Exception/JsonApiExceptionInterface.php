<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Exception;

/**
 * Отказ клиенту: общее у всех исключений движка, которые значат «запрос плохой», а не «код сломан». Приложению
 * достаточно одной ветки `catch (JsonApiExceptionInterface $exception)`, чтобы перевести отказ в свой формат ответа.
 *
 * Реализуют: `Parser\Exception\InvalidQueryException`, `Parser\Exception\InvalidDocumentException`, `Parser\Exception\ResourceNotFoundException`
 * (разбор, до первого запроса), `Executor\Exception\SelectNotFoundException` (чтение),
 * `Executor\Exception\WriteNotFoundException`, `Executor\Exception\WriteForbiddenException`,
 * `Executor\Exception\WriteInvalidAttributeException`, `Executor\Exception\WriteConstraintException`
 * (запись). Всё остальное из движка — `LogicException` (ошибка описания или кода), исключения PDO (ошибка базы, не
 * узнанная как нарушение ограничения), исключение контейнера — отказом клиенту не является: это 500.
 *
 * `Resource\Exception\InvalidAttributeException` интерфейс не реализует: его бросает код ресурса, а до приложения оно доходит
 * уже как `WriteInvalidAttributeException` с типом и именем ресурса.
 *
 * Подробности, которых нет в интерфейсе (тип и id ресурса, вид и имя ограничения базы), — в свойствах самих классов.
 */
interface JsonApiExceptionInterface extends \Throwable
{
    /**
     * Статус HTTP ответа: 400, 403, 404 или 409.
     */
    public function getStatus(): int;

    /**
     * Машинный код причины.
     */
    public function getReason(): ErrorReason;

    /**
     * Место отказа в том виде, в каком оно известно: параметр запроса (`filter[status]`), JSON Pointer в документе
     * записи (`/data/attributes/name` — имя атрибута или связи в нём последним), имя атрибута (значение не принял
     * ресурс), параметр маршрута (`id`). null — места нет: ресурс не найден при выполнении, нарушено ограничение
     * базы (какой атрибут виноват, база не говорит).
     */
    public function getPointer(): ?string;

    /**
     * Объект ошибки JSON:API: `status`, `title`, `detail` и, где известно, `source` или `meta`.
     *
     * @return array<string, mixed>
     */
    public function toError(): array;
}
