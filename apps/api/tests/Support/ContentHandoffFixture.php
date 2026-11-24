<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use Doctrine\DBAL\Connection;

final class ContentHandoffFixture
{
    public const string SECOND_EVENT = '00000000-0000-4000-8000-000000000004';

    /** @param array<string, mixed> $changes */
    public static function apply(Connection $db, bool $changed = false, array $changes = []): string
    {
        $items = ContentSnapshotFixture::items();
        $items[] = array_replace($items[2], ['id' => self::SECOND_EVENT]);
        if ($changed) {
            $items[2] = array_replace($items[2], ['priceMinor' => 29900, 'status' => 'hidden', 'capacity' => 1]);
        }
        $items[2] = array_replace($items[2], $changes);
        $client = ContentSnapshotFixture::client(ContentSnapshotFixture::snapshot($items));
        $consumer = new SnapshotConsumer($client, new SnapshotSchema('https://cms.example.test'), 'service-read-key');

        return (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once();
    }
}
