<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Container;

use PDO;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\CertificateWithDetailResource;
use Ggs\JsonApiEngine\Example\Resource\DeliveryResource;
use Ggs\JsonApiEngine\Example\Resource\DetailResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Объекты всех ресурсов примера (`example/Resource/`) для `ArrayContainer`: сборщики (`ReaderBuilder`,
 * `WriterBuilder`) берут ресурс из контейнера зависимостей по имени класса, поэтому контейнер примера или теста
 * должен их содержать. В приложении ресурсы создаёт его собственный контейнер вместе с зависимостями конструктора;
 * у записываемых ресурсов примера зависимость одна — подключение к базе, которым они пишут себя
 * (`Example\Database\MainTableWriter`); ресурсы «только чтение» создаются без аргументов.
 *
 * Каждый вызов создаёт новые объекты. Ресурсы, объявленные в самих файлах примеров и в тестах, сюда не входят: их
 * добавляет в контейнер тот, кто их объявил.
 */
final class ExampleResources
{
    /**
     * @param PDO $pdo подключение, которым пишут себя записываемые ресурсы: то же, что у `WriterBuilder`
     * @return list<AbstractResource>
     */
    public static function getAll(PDO $pdo): array
    {
        return [
            new CertificateResource(
                pdo: $pdo,
            ),
            new CertificateWithDetailResource(
                pdo: $pdo,
            ),
            new DeliveryResource(
                pdo: $pdo,
            ),
            new DetailResource(
                pdo: $pdo,
            ),
            new DomainResource(
                pdo: $pdo,
            ),
            new LogResource(),
            new ProviderResource(),
        ];
    }
}
