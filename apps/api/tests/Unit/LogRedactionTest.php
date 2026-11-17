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
