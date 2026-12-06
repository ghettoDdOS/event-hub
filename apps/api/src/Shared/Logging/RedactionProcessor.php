<?php

declare(strict_types=1);

namespace App\Shared\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsMonologProcessor(priority: -1024)]
final readonly class RedactionProcessor
{
    public function __construct(private RequestStack $requests)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        // Allow structured operational fields, never arbitrary bodies, URLs or exceptions.
        $context = [];
        foreach (['requestId', 'code', 'probe'] as $key) {
            $value = $record->context[$key] ?? null;
            if (is_string($value) && 1 === preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $value)) {
                $context[$key] = $value;
            }
        }
        if (is_int($record->context['status'] ?? null)) {
            $context['status'] = $record->context['status'];
        }
        $cmsRequestId = $record->context['cmsRequestId'] ?? null;
        if ('cms_assignment_checked' === $record->message && is_string($cmsRequestId) && 1 === preg_match('/\A[0-9a-f]{32}\z/', $cmsRequestId)) {
            $context['cmsRequestId'] = $cmsRequestId;
        }
        foreach (['orderId', 'operationId', 'intentId'] as $key) {
            $value = $record->context[$key] ?? null;
            if (is_string($value) && 1 === preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $value)) {
                $context[$key] = $value;
            }
        }
        if ($request = $this->requests->getMainRequest()) {
            $context['requestId'] = $request->attributes->getString('requestId');
        }
        $message = in_array($record->message, ['api_request_failed', 'technical_probe_handled', 'booking_accepted', 'background_delivery_error', 'cms_assignment_checked'], true)
            ? $record->message
            : 'application_event';

        return $record->with(message: $message, context: $context, extra: []);
    }
}
