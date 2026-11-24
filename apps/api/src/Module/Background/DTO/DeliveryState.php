<?php

declare(strict_types=1);

namespace App\Module\Background\DTO;

enum DeliveryState: string
{
    case Processing = 'processing';
    case Completed = 'completed';
    case RetryWait = 'retry_wait';
    case Failed = 'failed';
    case FailureReported = 'failure_reported';
}
