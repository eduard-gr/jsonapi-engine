<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Описание связи между ресурсами: какой ресурс подключается к ресурсу-владельцу и по какому ключу.
 *
 * Ресурс-владелец объявляет свои связи в `getRelationships()` (имя связи → связь); каждую из них клиент может
 * подключить через `include`. Сама связь хранит только данные: ресурс на другой стороне и ключ.
 *
 * Ключ — `relation`: `[колонка владельца, колонка ресурса resource]`. Ресурсы объединяются по равенству этих
 * колонок: строка ресурса принадлежит строке владельца, если `владелец.relation[0] = ресурс.relation[1]`.
 * Колонки — колонки ресурсов (колонки сущностей их моделей, константы сущностей), а не имена
 * атрибутов в API; обе — целые числа (`INT`), потому что ключи сравнивает и PHP (хеш-таблицы, слияние потоков).
 *
 * Вид связи (класс-наследник) говорит, сколько строк на каждой стороне и на какой стороне лежит ключ, а от этого
 * зависит, как связь выполняется (какое поддерево узлов `Plan` строится):
 *  - `OneToOne` — не больше одной строки ресурса у владельца; ключ у ресурса, его колонка уникальна.
 *    `certificate.detail`: `[id, certificate_id]` → `certificates.id = certificate_details.certificate_id`.
 *    Ресурс читается тем же SQL-запросом, что и владелец (`JOIN`): `EntitySharedWindowReader`, `EntitySharedJoinReader`,
 *    `EntitySharedAdvanceReader`;
 *  - `ManyToOne` — не больше одной строки ресурса у владельца; ключ у владельца: внешний ключ на первичный ключ
 *    ресурса. `certificate.provider`: `[provider_id, id]` → `certificates.provider_id = providers.id`.
 *    Связь пишет сериализация владельца (связь по внешнему ключу), ресурс читается отдельным SQL-запросом: `PreloadReader`;
 *  - `OneToMany` — любое число строк ресурса у владельца; ключ у ресурса: внешний ключ на колонку владельца.
 *    `certificate.domains`: `[id, certificate_id]` → `certificates.id = domains.certificate_id`.
 *    Ресурс читается отдельным SQL-запросом: `HashNestJoinReader` или `MergeNestJoinReader`.
 *
 * Обязательность (`required`) — маска операций записи владельца, в которых связь должна быть прислана непустой:
 * `AbstractResource::INSERT` — у каждого нового владельца (корень POST и новый ресурс по `lid`), `AbstractResource::UPDATE` — в
 * каждом изменении владельца (корень PATCH и ребёнок `{id}` с ресурсом в `included`):
 * `new OneToMany(resource: …, relation: …, required: AbstractResource::INSERT)`. Непустая — связь «к одному» не `null`,
 * у связи «ко многим» в списке назван хотя бы один ребёнок (список — полный состав связи: неназванных после
 * запроса не останется). Проверяет `Parser\Write\WriteDocumentParser` по форме документа, до первого запроса (400); после создания
 * владельца правило с одним `INSERT` не действует — детей можно удалить. Обязательной бывает только связь, которую
 * пишут через владельца: по внешнему ключу или по владению (`OneToMany`/`OneToOne` от его первичного ключа). То же
 * у атрибута — параметр `required` в `#[ResourceAttribute]`.
 *
 * Связь сама ничего не выполняет: план строят руками (`example/document.php`), планировщика пока нет.
 *
 * В дереве запроса вид связи — строка `one-to-one`, `many-to-one` или `one-to-many`
 * (`QueryParser::relationshipType()`).
 * `AbstractResource::validate()` проверяет имя связи, что `resource` — наследник `AbstractResource`, что колонки `relation` есть
 * в моделях и имеют тип `INT`, и уникальность колонки ресурса у `OneToOne`.
 */
abstract readonly class Relationship
{
    /**
     * @param class-string<AbstractResource> $resource ресурс на другой стороне связи
     * @param list<string>           $relation [колонка владельца, колонка ресурса resource]
     * @param int                    $required когда клиент обязан прислать связь непустой: маска `AbstractResource::INSERT`
     *                                         и `AbstractResource::UPDATE`; `0` — никогда (см. выше)
     */
    public function __construct(
        public string $resource,
        public array $relation,
        public int $required = 0,
    ) {
    }

}
