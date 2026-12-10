<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Schema;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Предок запрошенного ресурса в адресе вместе со связью, по которой к нему привязан следующий ресурс адреса (его
 * ребёнок). Строит `Schema::getLinks()`; из звеньев оба планировщика собирают своё: чтение — предков корневой строки
 * (`Plan\Select\SelectPlanner`), запись — проверку родителя (`Plan\Write\WritePlanner`).
 *
 * `/certificates/1/domains`: предок `certificate` 1, связь `domains`, ключ `id` (его первичный ключ), колонка
 * `certificate_id` (колонка связи у домена). Иммутабелен.
 */
final readonly class SchemaLink
{
    /**
     * @param class-string<AbstractResource> $resource ресурс-предок
     * @param int                            $id       его id из адреса
     * @param string                         $name     имя связи предка, ведущей к следующему ресурсу адреса
     * @param string                         $key      колонка модели предка — ключ связи с ребёнком (первичный ключ)
     * @param string                         $column   колонка модели ребёнка — колонка связи с предком
     */
    public function __construct(
        public string $resource,
        public int $id,
        public string $name,
        public string $key,
        public string $column,
    ) {}
}
