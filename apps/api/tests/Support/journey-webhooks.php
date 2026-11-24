<?php

declare(strict_types=1);

if ('/health' === $_SERVER['REQUEST_URI'] && 'GET' === $_SERVER['REQUEST_METHOD']) {
    http_response_code(204);

    return;
}
$id = $_SERVER['HTTP_X_GATEWAY_EVENT_ID'] ?? '';
$signature = $_SERVER['HTTP_X_GATEWAY_SIGNATURE'] ?? '';
$body = file_get_contents('php://input', length: 65537);
if ('/webhooks/gateway' !== $_SERVER['REQUEST_URI'] || 'POST' !== $_SERVER['REQUEST_METHOD']
    || 1 !== preg_match('/\A[0-9a-f-]{36}\z/', $id) || 1 !== preg_match('/\Asha256=[0-9a-f]{64}\z/', $signature)
    || false === $body || \strlen($body) > 65536) {
    http_response_code(400);

    return;
}
// Preserve the provider's exact signed bytes for deliberate delivery order in the journey.
http_response_code(false === file_put_contents("/webhooks/$id.json", json_encode([
    'id' => $id, 'signature' => $signature, 'body' => $body,
], JSON_THROW_ON_ERROR), LOCK_EX) ? 500 : 204);
