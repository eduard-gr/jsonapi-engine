<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Exception;

/**
 * Причина отказа клиенту — машинный код, по которому приложение решает, что делать с исключением движка
 * (`JsonApiExceptionInterface::getReason()`). Значение case — стабильная строка для журналов и ответов; текст
 * исключения (`getMessage()`) — для человека и может меняться.
 *
 * Один статус HTTP бывает у разных причин (400 — и кривой запрос, и значение атрибута, и `CHECK` базы), поэтому
 * причина — отдельно от статуса.
 */
enum ErrorReason: string
{
    /** Параметр запроса (`include`, `fields`, `filter`, `sort`) не прошёл разбор по ресурсу — 400 */
    case InvalidQuery = 'invalid-query';

    /** Документ записи не прошёл разбор: форма, неизвестный атрибут, `null` без `nullable`, обязательное — 400 */
    case InvalidDocument = 'invalid-document';

    /** Метод записи ресурсу не разрешён или прислан клиентский `id` — 403 */
    case Forbidden = 'forbidden';

    /** `type` или `id` корня документа не совпали с маршрутом — 409 */
    case Conflict = 'conflict';

    /** Ресурса из адреса нет (или он не виден): при разборе, чтении или записи — 404 */
    case NotFound = 'not-found';

    /** Значение атрибута не принял ресурс или проверка типа — 400 */
    case InvalidAttribute = 'invalid-attribute';

    /** Внешний ключ: запись сослалась на ресурс, которого нет, — 404 */
    case RelatedNotFound = 'related-not-found';

    /** Внешний ключ: на удаляемый ресурс ещё ссылаются — 409 */
    case StillReferenced = 'still-referenced';

    /** Уникальность: значение уже занято другой строкой — 409 */
    case NotUnique = 'not-unique';

    /** `NOT NULL`: колонка осталась без значения — 400 */
    case MissingValue = 'missing-value';

    /** `CHECK`: значение или сочетание значений не прошло правило таблицы — 400 */
    case CheckFailed = 'check-failed';
}
