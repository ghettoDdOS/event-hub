<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;

final class LiveSnapshotProbe
{
    public const string EVENT = '0041f13e-d3a0-44f6-a4ce-c1a5c975d1ff';
    public const string BARRIER = '6741f58d-d021-4a63-9d28-5b461cb7a181';

    public static function consumer(Connection $db, ContainerInterface $container): SnapshotConsumer
    {
        if ('eventhub_business_api_gate111' !== $db->fetchOne('SELECT current_database()')) {
            throw new \LogicException('The live probe requires the dedicated gate database.');
        }
        $key = getenv('CMS_READ_KEY');
        $media = getenv('CMS_MEDIA_ORIGIN');
        $origin = getenv('CMS_API_URL');
        $ca = getenv('CMS_TEST_CA_FILE');
        if ('https://cms-snapshots-71.eventhub.test:8443' !== $origin
            || !is_string($key) || '' === $key || !is_string($media) || !is_string($ca) || !is_readable($ca)) {
            throw new \LogicException('The scoped test-only CMS TLS environment is required.');
        }

        return new SnapshotConsumer($container->get('test.cms.client'), new SnapshotSchema($media), $key, origin: $origin);
    }
}
