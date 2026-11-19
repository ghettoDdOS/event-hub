<?php

declare(strict_types=1);

require '/app/vendor/autoload.php';
\EventHub\Content\Tests\Support\Cms::boot();
if (class_exists(\EventHub\Content\Module::class, false)) {
    throw new RuntimeException('Autoload probe must start before the module class is loaded');
}
if (!\Bitrix\Main\Loader::includeModule('eventhub.content')
    || !class_exists(\EventHub\Content\Module::class)
    || \EventHub\Content\Module::ID !== 'eventhub.content') {
    throw new RuntimeException('Fresh process D7 module autoload failed');
}
echo "D7 autoload verified\n";
