<?php

declare(strict_types=1);

namespace App\Integration\Messaging;

enum PublishOutcome: string
{
    case Confirmed = 'confirmed';
    case Unroutable = 'amqp_unroutable';
    case Nacked = 'amqp_nack';
    case ConfirmTimeout = 'amqp_confirm_timeout';
    case TransportError = 'amqp_transport_error';
}
