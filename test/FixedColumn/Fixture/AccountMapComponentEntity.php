<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Настройки карты аккаунта: строки `pb_user_component` с `pbcom_id = 70`. Ключ таблицы составной — (аккаунт,
 * компонент); компонент закрыт постоянной колонкой, и среди таких строк аккаунт уникален — он объявлен `PRIMARY` и
 * становится `id` ресурса. Суррогатный ключ таблице не нужен.
 */
final class AccountMapComponentEntity extends DatabaseEntitySource
{
    public const array TABLE = ['pb_user_component'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ACCOUNT_ID = 'pbup_id';

    #[EntityAttribute(type: self::INT, mode: self::READ | self::FIXED, value: 70)]
    public const string COMPONENT_ID = 'pbcom_id';

    #[EntityAttribute(type: self::JSON, nullable: true)]
    public const string DATA = 'pbucom_data';
}
