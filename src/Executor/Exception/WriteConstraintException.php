<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use PDOException;

/**
 * Запрос на запись нарушил ограничение базы: внешний ключ, уникальность, `NOT NULL` или `CHECK`. Пара к
 * `WriteNotFoundException`: тоже ошибка выполнения, а не разбора — существование цели связи и занятость уникального
 * значения знает только база. Превращается в ошибку JSON:API; вид ограничения — в `$constraint`:
 *  - `FOREIGN_KEY`, 404 — вставка или изменение сослались на ресурс, которого нет (связь по внешнему ключу
 *    `{type, id}` с несуществующим `id`); JSON:API требует 404 для запроса, который называет несуществующий
 *    связанный ресурс;
 *  - `FOREIGN_KEY`, 409 — удаление (в том числе удаление неназванных детей при полной замене) упёрлось в строку,
 *    которая ещё ссылается на удаляемую, а каскада у этого ключа нет;
 *  - `UNIQUE`, 409 — значение, уникальное в таблице, уже занято другой строкой (`domain_name` домена);
 *  - `NOT_NULL`, 400 — колонка без значения по умолчанию осталась без значения: клиент не прислал атрибут, который
 *    описание не объявило обязательным (`required`), или описание разрешило `null` (`nullable`), а колонка — нет;
 *  - `CHECK`, 400 — значение или сочетание значений не прошло правило таблицы («широта и долгота только вместе»).
 *
 * Имя нарушенного ограничения (у `NOT_NULL` — колонки) — в `$name`, если база назвала его в тексте ошибки: по нему
 * приложение может дать свой текст отказа. Клиенту оно не отдаётся.
 *
 * Статус внешнего ключа выбирается по виду операции, а не по тексту ошибки базы: удаление — 409, вставка и
 * изменение — 404 (считается, что изменение первичный ключ не меняет и может нарушить только свою ссылку).
 *
 * Запись выполняют методы ресурсов (`Resource\InsertInterface`, `UpdateInterface`, `DeleteInterface`), их запросов
 * библиотека не видит: нарушение выходит из метода как `PDOException`, и `WriteOperationWriter` переводит его
 * (`of()`) по классу операции, добавляя тип и имя ресурса операции (`id` или `lid`) в `meta`. Удаление текущего
 * ребёнка при замене связи «к одному» идёт мимо развилки — там то же делает `EntityManualReplaceWriter` (тип и `id`
 * ребёнка). `StatementRunner` (запросы самой библиотеки, только чтение) переводит так же, без ресурса. Приложение,
 * которое само превращает ошибки базы в свои исключения, перевода не получит. Какая именно связь или какой атрибут
 * нарушили ограничение,
 * ошибка не говорит: SQLite имени ключа не сообщает, а текст ошибки базы (имена таблиц, колонок и ключей) клиенту не
 * отдаётся — он в `getPrevious()`.
 *
 * Узнаётся нарушение по SQLSTATE PostgreSQL: `23503` (`foreign_key_violation`) и `23001` (`restrict_violation`),
 * `23505` (`unique_violation`), `23502` (`not_null_violation`), `23514` (`check_violation`); у SQLite примера —
 * `23000` с кодом 19 и началом текста (`FOREIGN KEY constraint failed`, `UNIQUE constraint failed`, `NOT NULL
 * constraint failed`, `CHECK constraint failed`). Остальные ошибки базы (тип или длина значения, взаимная блокировка)
 * — по-прежнему исключения PDO как есть.
 *
 * Не покрывает: отложенное ограничение (`DEFERRABLE INITIALLY DEFERRED`) — оно срабатывает на `COMMIT` у вызывающего;
 * ошибку базы, которую метод ресурса перехватил или обернул в исключение другого класса. Часть запроса к моменту ошибки могла выполниться — откатить её должна транзакция вызывающего (в
 * PostgreSQL транзакция после ошибки и так прервана).
 */
final class WriteConstraintException extends \RuntimeException implements JsonApiExceptionInterface
{
    public const string FOREIGN_KEY = 'foreign-key';
    public const string UNIQUE = 'unique';
    public const string NOT_NULL = 'not-null';
    public const string CHECK = 'check';

    /**
     * @param string                $constraint вид ограничения: `FOREIGN_KEY`, `UNIQUE`, `NOT_NULL` или `CHECK`
     * @param string                $status     `404`, `409` или `400` (см. докблок класса)
     * @param string|null           $type       JSON:API type ресурса операции; null — ресурс неизвестен
     * @param array<string, string> $identity   имя ресурса для `meta`: `['id' => …]`, `['lid' => …]` или пусто
     * @param string|null           $name       имя нарушенного ограничения в базе (у `NOT_NULL` — имя колонки), как
     *                                          его назвала база в тексте ошибки; null — не удалось узнать. Для
     *                                          приложения: в ошибку клиенту (`toError()`) не попадает
     */
    public function __construct(
        public readonly string $constraint,
        public readonly string $status,
        string $detail,
        \Throwable $previous,
        public readonly ?string $type = null,
        public readonly array $identity = [],
        public readonly ?string $name = null,
    ) {
        parent::__construct($detail, 0, $previous);
    }

    /**
     * Ошибка базы → исключение записи; null — это не нарушение известного ограничения (вызывающий бросает исходное).
     *
     * @param bool $is_delete запрос — `DELETE`: нарушение внешнего ключа — 409, иначе (`INSERT`, `UPDATE`) — 404
     */
    public static function of(PDOException $exception, bool $is_delete): ?self
    {
        $constraint = self::getConstraint(exception: $exception);
        if ($constraint === null) {
            return null;
        }
        $name = self::getConstraintName(message: $exception->getMessage());
        if ($constraint === self::UNIQUE) {
            return new self(
                constraint: $constraint,
                status: '409',
                detail: 'a resource with the same unique value already exists',
                previous: $exception,
                name: $name,
            );
        }
        if ($constraint === self::NOT_NULL) {
            return new self(
                constraint: $constraint,
                status: '400',
                detail: 'a value that the resource can not be stored without is missing',
                previous: $exception,
                name: $name,
            );
        }
        if ($constraint === self::CHECK) {
            return new self(
                constraint: $constraint,
                status: '400',
                detail: 'a value does not satisfy a rule of the resource',
                previous: $exception,
                name: $name,
            );
        }
        if ($is_delete) {
            return new self(
                constraint: $constraint,
                status: '409',
                detail: 'the resource is still referenced by another resource',
                previous: $exception,
                name: $name,
            );
        }

        return new self(
            constraint: $constraint,
            status: '404',
            detail: 'a related resource does not exist',
            previous: $exception,
            name: $name,
        );
    }

    /**
     * Вид нарушенного ограничения по ошибке базы; null — ошибка другая.
     */
    private static function getConstraint(PDOException $exception): ?string
    {
        $state = (string) $exception->getCode();
        if ($state === '23503' || $state === '23001') {
            return self::FOREIGN_KEY;
        }
        if ($state === '23505') {
            return self::UNIQUE;
        }
        if ($state === '23502') {
            return self::NOT_NULL;
        }
        if ($state === '23514') {
            return self::CHECK;
        }
        // SQLite: один SQLSTATE и один код на все ограничения, вид — только в тексте
        if ($state !== '23000' || ($exception->errorInfo[1] ?? null) !== 19) {
            return null;
        }
        $message = $exception->getMessage();
        if (str_contains($message, 'FOREIGN KEY constraint failed')) {
            return self::FOREIGN_KEY;
        }
        if (str_contains($message, 'UNIQUE constraint failed')) {
            return self::UNIQUE;
        }
        if (str_contains($message, 'NOT NULL constraint failed')) {
            return self::NOT_NULL;
        }
        if (str_contains($message, 'CHECK constraint failed')) {
            return self::CHECK;
        }

        return null;
    }

    /**
     * Имя ограничения из текста ошибки базы; null — в тексте его нет или текст не того вида (сообщения PostgreSQL
     * не на английском).
     *
     * PostgreSQL: `… violates check constraint "station_check"`, `… violates foreign key constraint "…"`,
     * `… violates unique constraint "…"`; у `NOT NULL` ограничение безымянное — берётся колонка:
     * `null value in column "name" of relation "station" violates not-null constraint`. SQLite: имя после
     * двоеточия — `CHECK constraint failed: station_check`, `NOT NULL constraint failed: station.name`,
     * `UNIQUE constraint failed: station.name` (у внешнего ключа имени нет).
     */
    private static function getConstraintName(string $message): ?string
    {
        if (preg_match('/null value in column "([^"]+)"/', $message, $match) === 1) {
            return $match[1];
        }
        if (preg_match('/constraint "([^"]+)"/', $message, $match) === 1) {
            return $match[1];
        }
        if (preg_match('/(?:CHECK|NOT NULL|UNIQUE) constraint failed: (\S+)/', $message, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Та же ошибка с ресурсом операции (`WriteOperationWriter`).
     *
     * @param array<string, string> $identity
     */
    public function withResource(string $type, array $identity): self
    {
        return new self(
            constraint: $this->constraint,
            status: $this->status,
            detail: $this->getMessage(),
            previous: $this->getPrevious() ?? $this,
            type: $type,
            identity: $identity,
            name: $this->name,
        );
    }

    #[\Override]
    public function getStatus(): int
    {
        return (int) $this->status;
    }

    #[\Override]
    public function getReason(): ErrorReason
    {
        if ($this->constraint === self::UNIQUE) {
            return ErrorReason::NotUnique;
        }
        if ($this->constraint === self::NOT_NULL) {
            return ErrorReason::MissingValue;
        }
        if ($this->constraint === self::CHECK) {
            return ErrorReason::CheckFailed;
        }

        return $this->status === '404' ? ErrorReason::RelatedNotFound : ErrorReason::StillReferenced;
    }

    /**
     * Какой атрибут или связь нарушили ограничение, база не говорит: места у ошибки нет (имя ограничения — в `$name`).
     */
    #[\Override]
    public function getPointer(): ?string
    {
        return null;
    }

    /**
     * @return array{status: string, title: string, detail: string, meta?: array<string, string>}
     */
    #[\Override]
    public function toError(): array
    {
        $title = 'Conflict';
        if ($this->status === '404') {
            $title = 'Related resource not found';
        }
        if ($this->status === '400') {
            $title = $this->constraint === self::CHECK ? 'Invalid value' : 'Missing value';
        }
        $error = ['status' => $this->status, 'title' => $title, 'detail' => $this->getMessage()];
        if ($this->type !== null) {
            $error['meta'] = ['type' => $this->type, ...$this->identity];
        }

        return $error;
    }
}
