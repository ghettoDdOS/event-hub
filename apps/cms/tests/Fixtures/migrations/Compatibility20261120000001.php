<?php

declare(strict_types=1);

namespace Sprint\Migration;

use Bitrix\Main\Config\Option;

final class Compatibility20261120000001 extends Version
{
    public function up(): void
    {
        Option::set('eventhub.content.gate', $this->getVersionConfig()->getVal('gate_option'), 'created');
    }
}
