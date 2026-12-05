<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Route;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Звено пути маршрута (`RoutePath`): ресурс и его id из адреса. `/certificates/1` —
 * `new RouteSegment(resource: CertificateResource::class, id: 1)`; `/domains` без id —
 * `new RouteSegment(resource: DomainResource::class)`.
 *
 * Через маршрут передаются только первичные ключи — только чтобы задать путь (решение пользователя): других
 * условий у звена нет, колонку первичного ключа движок берёт из описания ресурса. id — целое: что строка из
 * адреса — число, проверяет вызывающий (маршрутизатор).
 *
 * Только данные: допустимо ли звено на своём месте, проверяет `RoutePath`. Иммутабелен.
 */
final readonly class RouteSegment
{
    /**
     * @param class-string<AbstractResource> $resource ресурс звена
     * @param int|null                       $id       его id из адреса; null — id в адресе нет (только у последнего
     *                                                 звена: коллекция)
     */
    public function __construct(
        public string $resource,
        public ?int $id = null,
    ) {}
}
