<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\ReadModel;

use Doctrine\DBAL\Connection;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Enqueue\CachedConnectionFactory;
use Enqueue\Dbal\DbalContext;
use Interop\Queue\ConnectionFactory;

/**
 * The connection of the read models. Built from the very `DbalConnectionFactory` service Ecotone uses, so the
 * projection writes in the command's transaction and queries see what the command wrote.
 *
 * @internal
 */
final class ReadModelConnection
{
    public static function of(ConnectionFactory $connectionFactory): Connection
    {
        $context = CachedConnectionFactory::createFor(new DbalReconnectableConnectionFactory($connectionFactory))->createContext();
        \assert($context instanceof DbalContext);

        return $context->getDbalConnection();
    }

    public static function toDate(?string $value): ?\DateTimeImmutable
    {
        return $value === null ? null : new \DateTimeImmutable($value);
    }
}
