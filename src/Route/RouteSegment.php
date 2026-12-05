<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Route;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;

/**
 * Звено пути маршрута (`RoutePath`): ресурс и его id из адреса. `/certificates/1` —
 * `RouteSegment::ofAddress(resource: CertificateResource::class, id: '1')`; `/domains` без id —
 * `new RouteSegment(resource: DomainResource::class)`.
 *
 * Через маршрут передаются только первичные ключи — только чтобы задать путь (решение пользователя): других
 * условий у звена нет, колонку первичного ключа движок берёт из описания ресурса.
 *
 * id — целое. Строку из адреса превращает в него `ofAddress()`: она же отвергает запись, которая не может быть id
 * (`isCanonicalId()`), — такого ресурса быть не может, 404. Конструктор принимает уже проверенное целое.
 *
 * Допустимо ли звено на своём месте, проверяет `RoutePath`. Иммутабелен.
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

    /**
     * Звено с id строкой, как она пришла в адресе.
     *
     * @param class-string<AbstractResource> $resource ресурс звена
     * @param string                         $id       id из адреса
     * @throws ResourceNotFoundException если id не в канонической записи (404): `" 1"`, `"01"`, `"1.0"`,
     *                                   `"1 OR 1=1"` при приведении к целому адресовали бы ресурс 1
     */
    public static function ofAddress(string $resource, string $id): self
    {
        if (!self::isCanonicalId(id: $id)) {
            throw new ResourceNotFoundException(
                type: $resource::getType(),
                parameter: 'id',
                value: $id,
            );
        }

        return new self(
            resource: $resource,
            id: (int) $id,
        );
    }

    /**
     * id в канонической записи: строка цифр без ведущих нулей, не больше `PHP_INT_MAX`. Дальше id становится целым,
     * и без этого у одной строки базы было бы много записей: `"1"` и `"001"` — разные строки, но один ресурс, а
     * число длиннее 64 бит при приведении становится `PHP_INT_MAX` и адресует ресурс с этим id.
     */
    public static function isCanonicalId(string $id): bool
    {
        return ctype_digit($id) && (string) (int) $id === $id;
    }
}
