<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Background\DTO\OutboxClaim;
use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection as AmqpConnection;

final class BackgroundProbe
{
    public const string REFERENCE = 'c2e09291-3906-41d9-aeef-817353074a80';

    public static function dsn(): string
    {
        $dsn = getenv('MESSENGER_TRANSPORT_DSN');
        if (false === $dsn) {
            throw new \RuntimeException('The isolated test database and broker must be configured.');
        }

        return $dsn;
    }

    public static function queue(string $name): \AMQPQueue
    {
        return AmqpConnection::fromDsn(self::dsn(), ['auto_setup' => false])->queue($name);
    }

    public static function claim(Connection $db, string $type, string $worker, int $schemaVersion = 1): OutboxClaim
    {
        $outbox = new Outbox($db);
        $id = $db->transactional(static fn (): string => $outbox->append('probe:'.bin2hex(random_bytes(12)), $type, $schemaVersion, self::REFERENCE));
        $claim = $outbox->claim($worker, 1, 30)[0] ?? null;
        if ($claim?->id !== $id) {
            throw new \RuntimeException('An isolated empty test outbox is required.');
        }

        return $claim;
    }

    public static function forget(Connection $db, OutboxClaim ...$claims): void
    {
        foreach ($claims as $claim) {
            $db->executeStatement('DELETE FROM public.background_outbox WHERE id = ?', [$claim->id]);
        }
    }
}
