<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;

final class ContentRevision
{
    public static function invalidate(): void
    {
        $db = Application::getConnection();
        if (!$db instanceof MysqliConnection) {
            throw new \DomainException('Cannot invalidate content');
        }
        $db->queryExecute('UPDATE b_eventhub_content_revision SET REVISION=REVISION+1 WHERE SINGLETON_ID=1');
        if ($db->getAffectedRowsCount() !== 1) {
            throw new \DomainException('Cannot invalidate content');
        }
    }
}
