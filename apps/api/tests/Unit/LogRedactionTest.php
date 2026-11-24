<?php

declare(strict_types=1);

use App\Shared\Logging\RedactionProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

it('keeps safe correlation but never arbitrary log messages credentials or exception data', function (): void {
    $stack = new RequestStack();
    $request = Request::create('/?secret=query-secret');
    $request->attributes->set('requestId', 'safe-request-1');
    $stack->push($request);
    $handler = new TestHandler();
    $logger = new Logger('test', [$handler], [new RedactionProcessor($stack)]);
    $logger->error('failure postgresql://user:message-secret@db/app', [
        'Authorization' => 'Bearer auth-secret',
        'Cookie' => 'cookie-secret',
        'X-CSRF-Token' => 'csrf-secret',
        'body' => ['password' => 'body-secret'],
        'exception' => new RuntimeException('exception-secret'),
        'requestId' => 'forged-id',
    ]);
    $encoded = json_encode($handler->getRecords(), JSON_THROW_ON_ERROR);
    expect($encoded)->toContain('safe-request-1', 'application_event');
    foreach (['query-secret', 'message-secret', 'auth-secret', 'cookie-secret', 'csrf-secret', 'body-secret', 'exception-secret', 'forged-id'] as $secret) {
        expect($encoded)->not->toContain($secret);
    }
});

it('correlates a booking and a background operation in JSON without preserving provider data', function (): void {
    $stack = new RequestStack();
    $handler = new TestHandler();
    $logger = new Logger('test', [$handler], [new RedactionProcessor($stack)]);
    $order = '271d8283-27f0-468a-aa0d-21726801a8ae';
    $operation = 'fd65a4dd-09a1-4d0f-9ccb-d6a460009086';
    $intent = 'e406d389-ffb7-44b2-b5e9-bdc330b6cecd';
    $request = Request::create('/api/orders');
    $request->attributes->set('requestId', 'booking-request-1');
    $stack->push($request);
    $logger->info('booking_accepted', ['orderId' => $order, 'participant' => 'hidden@example.test']);
    $stack->pop();
    $logger->warning('background_delivery_error', [
        'orderId' => 'forged-order',
        'operationId' => $operation,
        'intentId' => $intent,
        'code' => 'external_outcome_unknown',
        'exception' => new RuntimeException('raw-provider-token'),
    ]);
    $encoded = json_encode($handler->getRecords(), JSON_THROW_ON_ERROR);
    expect($encoded)->toContain('booking_accepted', 'booking-request-1', $order, 'background_delivery_error', $operation, $intent, 'external_outcome_unknown')
        ->not->toContain('hidden@example.test', 'forged-order', 'raw-provider-token');
});
