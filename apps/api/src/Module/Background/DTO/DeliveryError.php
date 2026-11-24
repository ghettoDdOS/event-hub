<?php

declare(strict_types=1);

namespace App\Module\Background\DTO;

enum DeliveryError: string
{
    case Retryable = 'transient_handler_failure';
    case Permanent = 'permanent_handler_failure';
    case OutcomeUnknown = 'external_outcome_unknown';
    case LeaseExpired = 'lease_expired_outcome_unknown';
    case InvalidEnvelope = 'invalid_envelope';
    case UnsupportedEnvelope = 'unsupported_envelope';
}
